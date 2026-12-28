//! YouTube check: fetches the audio of one video with the `yt-dlp` the user installed, reads the
//! mark locally and deletes the audio. Nothing is bundled or downloaded by us, and nothing works
//! around a refusal: no cookies, no login, no geo or age tricks. If YouTube refuses, the user sees it.
//!
//! The web view only ever passes a video ID and a job number. The program to run, the URL, all
//! arguments, the paths and the consent are decided here.

use serde::{Deserialize, Serialize};
use std::ffi::OsString;
use std::io::Read;
use std::path::{Path, PathBuf};
use std::process::{Child, Command, ExitStatus, Stdio};
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::thread::JoinHandle;
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};
use tauri::{AppHandle, Emitter, Manager, State};
use tauri_plugin_dialog::DialogExt;

const TEMP_PREFIX: &str = "earmark-youtube-";
const PROGRESS_PREFIX: &str = "earmark-progress ";
/// The engine looks at 120 s per call, so longer videos are read in windows of that length.
const WINDOW_SECONDS: usize = 120;
/// A shorter rest is read together with the window before it.
const MIN_LAST_WINDOW_SECONDS: usize = 30;
/// As many candidates as the API takes per lookup.
const MAX_CANDIDATES: usize = 64;

#[derive(Clone, Copy)]
pub struct Limits {
    pub bytes: u64,
    pub minutes: u32,
    pub time: Duration,
}

/// The decoded audio is held in memory (measured: 2.2 GB at the peak for an hour, 0.4 GB for 4 min),
/// hence the length limit.
pub const LIMITS: Limits = Limits { bytes: 80 * 1024 * 1024, minutes: 60, time: Duration::from_secs(600) };

/// What went wrong, as shown per link. `kind` lets the UI tell a cancel from an error.
#[derive(Debug, Serialize, PartialEq)]
pub struct Failure {
    pub kind: &'static str,
    pub message: String,
}

fn failure(kind: &'static str, message: impl Into<String>) -> Failure {
    Failure { kind, message: message.into() }
}

fn cancelled() -> Failure {
    failure("cancelled", "Cancelled.")
}

fn too_large(limits: Limits) -> Failure {
    failure("too-large", format!("The audio is larger than the limit of {} MB.", limits.bytes / 1024 / 1024))
}

#[derive(Debug, Serialize)]
pub struct Report {
    pub candidates: Vec<String>,
    pub fingerprint: Vec<i64>,
    pub duration: f64,
}

#[derive(Clone, Serialize)]
pub struct Progress {
    pub phase: &'static str,
    pub percent: Option<u8>,
}

pub fn valid_video_id(id: &str) -> bool {
    id.len() == 11 && id.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_')
}

// ---------------------------------------------------------------------------
// finding yt-dlp

fn program_names() -> &'static [&'static str] {
    // Windows: only real executables. A .cmd or .bat would run through a shell.
    if cfg!(windows) {
        &["yt-dlp.exe"]
    } else if cfg!(target_os = "macos") {
        &["yt-dlp", "yt-dlp_macos"]
    } else {
        &["yt-dlp", "yt-dlp_linux"]
    }
}

/// Entries inside a mounted AppImage belong to the app, not to the user's system.
fn inside_app_image(dir: &Path) -> bool {
    std::env::var_os("APPDIR").is_some_and(|app| !app.is_empty() && dir.starts_with(app))
}

fn path_dirs() -> Vec<PathBuf> {
    let path = std::env::var_os("PATH").unwrap_or_default();
    std::env::split_paths(&path).filter(|d| d.is_absolute() && !inside_app_image(d)).collect()
}

fn version_dirs(parent: PathBuf, rest: &str) -> Vec<PathBuf> {
    let entries = std::fs::read_dir(parent).into_iter().flatten().flatten();
    entries.map(|e| e.path().join(rest)).collect()
}

/// Where package managers and pip put programs. Apps started from a desktop often get a short PATH.
fn usual_dirs() -> Vec<PathBuf> {
    let env_dir = |name: &str| std::env::var_os(name).map(PathBuf::from).filter(|p| p.is_absolute());
    let mut dirs = Vec::new();
    if cfg!(windows) {
        if let Some(local) = env_dir("LOCALAPPDATA") {
            dirs.push(local.join(r"Microsoft\WinGet\Links"));
            dirs.extend(version_dirs(local.join(r"Programs\Python"), "Scripts"));
        }
        if let Some(home) = env_dir("USERPROFILE") {
            dirs.push(home.join(r"scoop\shims"));
        }
        if let Some(data) = env_dir("ProgramData") {
            dirs.push(data.join(r"chocolatey\bin"));
        }
        if let Some(roaming) = env_dir("APPDATA") {
            dirs.extend(version_dirs(roaming.join("Python"), "Scripts"));
        }
        return dirs;
    }
    let home = env_dir("HOME");
    if let Some(home) = &home {
        dirs.extend([home.join(".local/bin"), home.join("bin")]);
    }
    if cfg!(target_os = "macos") {
        dirs.extend(["/opt/homebrew/bin", "/usr/local/bin", "/opt/local/bin"].map(PathBuf::from));
        if let Some(home) = &home {
            dirs.extend(version_dirs(home.join("Library/Python"), "bin"));
        }
    } else {
        let system = ["/usr/local/bin", "/usr/bin", "/snap/bin", "/home/linuxbrew/.linuxbrew/bin", "/run/current-system/sw/bin"];
        dirs.extend(system.map(PathBuf::from));
        if let Some(home) = &home {
            dirs.push(home.join(".nix-profile/bin"));
        }
    }
    dirs
}

#[cfg(unix)]
fn is_program(path: &Path) -> bool {
    use std::os::unix::fs::PermissionsExt;
    path.metadata().is_ok_and(|m| m.is_file() && m.permissions().mode() & 0o111 != 0)
}

#[cfg(not(unix))]
fn is_program(path: &Path) -> bool {
    path.is_file() && path.extension().is_some_and(|e| e.eq_ignore_ascii_case("exe"))
}

fn find_programs(dirs: &[PathBuf]) -> Vec<PathBuf> {
    let mut found = Vec::new();
    for path in dirs.iter().flat_map(|d| program_names().iter().map(move |n| d.join(n))) {
        if is_program(&path) && !found.contains(&path) {
            found.push(path);
        }
    }
    found
}

// ---------------------------------------------------------------------------
// running yt-dlp

/// The last 64 KB of a pipe, filled by its own thread.
struct Tail {
    bytes: Arc<Mutex<Vec<u8>>>,
    reader: JoinHandle<()>,
}

impl Tail {
    fn new(mut pipe: impl Read + Send + 'static) -> Self {
        const KEEP: usize = 64 * 1024;
        let bytes = Arc::new(Mutex::new(Vec::new()));
        let shared = bytes.clone();
        let reader = std::thread::spawn(move || {
            let mut chunk = [0u8; 4096];
            while let Ok(n @ 1..) = pipe.read(&mut chunk) {
                let mut all = shared.lock().unwrap();
                all.extend_from_slice(&chunk[..n]);
                let extra = all.len().saturating_sub(KEEP);
                all.drain(..extra);
            }
        });
        Tail { bytes, reader }
    }

    fn text(&self) -> String {
        String::from_utf8_lossy(&self.bytes.lock().unwrap()).into_owned()
    }

    /// Text after the process ended. A leftover grandchild may keep the pipe open: wait 2 s at most.
    fn final_text(&self) -> String {
        let end = Instant::now() + Duration::from_secs(2);
        while !self.reader.is_finished() && Instant::now() < end {
            std::thread::sleep(Duration::from_millis(5));
        }
        self.text()
    }
}

/// A running yt-dlp in its own process group; dropping it kills the whole tree (the standalone
/// yt-dlp is a launcher plus a child, and killing only the launcher would leave the child running).
struct Running {
    child: Child,
    ended: bool,
}

impl Running {
    fn poll(&mut self) -> std::io::Result<Option<ExitStatus>> {
        let status = self.child.try_wait()?;
        self.ended |= status.is_some();
        Ok(status)
    }
}

impl Drop for Running {
    fn drop(&mut self) {
        if self.ended {
            return;
        }
        #[cfg(unix)]
        // SAFETY: plain syscall. The child is not reaped yet, so its pid still names its group.
        unsafe {
            libc::kill(-(self.child.id() as i32), libc::SIGKILL);
        }
        #[cfg(windows)]
        {
            let root = std::env::var_os("SystemRoot").unwrap_or_else(|| r"C:\Windows".into());
            let mut kill = Command::new(Path::new(&root).join(r"System32\taskkill.exe"));
            hide_console(kill.args(["/T", "/F", "/PID", &self.child.id().to_string()]));
            let _ = kill.stdout(Stdio::null()).stderr(Stdio::null()).status();
        }
        let _ = self.child.kill();
        let _ = self.child.wait();
        // Its children die a moment later; wait for them, so nothing writes into the temp folder
        // while it is being deleted. Signal 0 only asks whether the group still exists.
        #[cfg(unix)]
        for _ in 0..100 {
            // SAFETY: plain syscall without effect on any process.
            if unsafe { libc::kill(-(self.child.id() as i32), 0) } != 0 {
                break;
            }
            std::thread::sleep(Duration::from_millis(10));
        }
    }
}

#[cfg(windows)]
fn hide_console(command: &mut Command) {
    use std::os::windows::process::CommandExt;
    const CREATE_NO_WINDOW: u32 = 0x0800_0000;
    command.creation_flags(CREATE_NO_WINDOW);
}

/// yt-dlp with a clean environment: PATH also covers the usual places (it may need its Python or
/// its JavaScript runtime from there), its own temp files go to `temp`, and the variables an
/// AppImage sets for its bundled libraries are removed.
fn tool_command(tool: &Path, args: &[OsString], temp: &Path) -> Command {
    let mut dirs = path_dirs();
    dirs.extend(tool.parent().map(Path::to_path_buf));
    dirs.extend(usual_dirs());
    let mut command = Command::new(tool);
    command.args(args).current_dir(temp).stdin(Stdio::null()).stdout(Stdio::piped()).stderr(Stdio::piped());
    if let Ok(path) = std::env::join_paths(dirs) {
        command.env("PATH", path);
    }
    for name in ["TMPDIR", "TEMP", "TMP"] {
        command.env(name, temp);
    }
    if std::env::var_os("APPDIR").is_some() {
        for name in ["LD_LIBRARY_PATH", "LD_PRELOAD", "PYTHONHOME", "PYTHONPATH"] {
            command.env_remove(name);
        }
    }
    #[cfg(unix)]
    std::os::unix::process::CommandExt::process_group(&mut command, 0);
    #[cfg(windows)]
    hide_console(&mut command);
    command
}

struct Output {
    success: bool,
    code: Option<i32>,
    stdout: String,
    stderr: String,
}

/// Runs the command until it ends or `watch` (called every 50 ms with stdout so far) gives a reason
/// to stop; then the process tree is killed.
fn run(mut command: Command, mut watch: impl FnMut(&Tail) -> Result<(), Failure>) -> Result<Output, Failure> {
    let child = command.spawn().map_err(|e| failure("tool", format!("Could not start yt-dlp: {e}")))?;
    let mut running = Running { child, ended: false };
    let stdout = Tail::new(running.child.stdout.take().expect("stdout is piped"));
    let stderr = Tail::new(running.child.stderr.take().expect("stderr is piped"));
    loop {
        let status = running.poll().map_err(|e| failure("tool", format!("Lost track of yt-dlp: {e}")))?;
        if let Some(status) = status {
            let (stdout, stderr) = (stdout.final_text(), stderr.final_text());
            return Ok(Output { success: status.success(), code: status.code(), stdout, stderr });
        }
        watch(&stdout)?;
        std::thread::sleep(Duration::from_millis(50));
    }
}

fn private_dir() -> Result<tempfile::TempDir, Failure> {
    let mut builder = tempfile::Builder::new();
    builder.prefix(TEMP_PREFIX);
    // On Windows the temp directory itself is private to the user.
    #[cfg(unix)]
    builder.permissions(std::os::unix::fs::PermissionsExt::from_mode(0o700));
    builder
        .tempdir()
        .map_err(|e| failure("failed", format!("Could not create a temporary folder: {e}")))
}

/// The version if this really is a yt-dlp that runs.
fn tool_version(tool: &Path, limit: Duration) -> Result<String, Failure> {
    let dir = private_dir()?;
    let start = Instant::now();
    let command = tool_command(tool, &["--ignore-config".into(), "--version".into()], dir.path());
    let out = run(command, |_| match start.elapsed() > limit {
        true => Err(failure("tool", "yt-dlp did not answer.")),
        false => Ok(()),
    })?;
    let line = out.stdout.lines().next().unwrap_or("").trim().to_string();
    let looks_like_date = line.len() < 40 && line.get(..5).is_some_and(|s| s.ends_with('.') && s[..4].bytes().all(|b| b.is_ascii_digit()));
    if out.success && looks_like_date {
        Ok(line)
    } else {
        Err(failure("tool", format!("{} is not a working yt-dlp.", tool.display())))
    }
}

// ---------------------------------------------------------------------------
// checking one video

fn arguments(url: &str, limits: Limits) -> Vec<OsString> {
    let args = [
        "--ignore-config",
        "--no-playlist",
        // Respect refusals: no fake origin address, nothing that needs an age check.
        "--xff",
        "never",
        "--age-limit",
        "17",
        "--match-filters",
        &format!("!is_live & !is_upcoming & duration<=?{}", limits.minutes * 60),
        // The engine reads AAC in M4A. Prefer stereo: some videos also offer 5.1.
        "--format",
        "bestaudio[ext=m4a][acodec^=?mp4a][audio_channels<=?2]/bestaudio[ext=m4a][acodec^=?mp4a]",
        "--max-filesize",
        &limits.bytes.to_string(),
        "--socket-timeout",
        "20",
        "--retries",
        "3",
        // The engine reads YouTube's fragmented M4A as it is; no ffmpeg needed.
        "--fixup",
        "never",
        "--no-part",
        "--newline",
        "--progress-template",
        &format!("download:{PROGRESS_PREFIX}%(progress.downloaded_bytes)s %(progress.total_bytes)s"),
        "--output",
        "audio.%(ext)s",
        "--",
        url,
    ];
    args.iter().map(OsString::from).collect()
}

fn download_percent(stdout: &str) -> Option<u8> {
    // The last line may be cut off; it only counts once its newline is there.
    let (complete, _) = stdout.rsplit_once('\n')?;
    let mut numbers = complete.lines().rev().find_map(|l| l.trim().strip_prefix(PROGRESS_PREFIX))?.split(' ');
    let (done, total): (f64, f64) = (numbers.next()?.parse().ok()?, numbers.next()?.parse().ok()?);
    (total > 0.0).then(|| (100.0 * done / total).clamp(0.0, 100.0) as u8)
}

/// YouTube's own words from yt-dlp's last error line, without the prefix and without yt-dlp's
/// advice to pass cookies (the app does not log in).
fn error_text(out: &Output) -> String {
    let Some(line) = out.stderr.lines().rev().find_map(|l| l.trim().strip_prefix("ERROR: ")) else {
        let code = out.code.map_or("without an exit code".into(), |c| format!("with exit code {c}"));
        return format!("yt-dlp stopped {code}.");
    };
    let line = match line.strip_prefix("[youtube] ").and_then(|l| l.split_once(": ")) {
        Some((_, rest)) => rest,
        None => line,
    };
    let line = ["Use --cookies", "; please report this issue"].iter().fold(line, |l, cut| l.split(cut).next().unwrap_or(l));
    line.trim().chars().take(400).collect()
}

/// Why a run left no audio file behind.
fn no_audio_reason(out: &Output, limits: Limits) -> Failure {
    let all = format!("{}\n{}", out.stdout, out.stderr);
    if !out.success {
        return if out.stderr.contains("Requested format is not available") {
            failure("no-m4a", "This video has no M4A/AAC audio, which is what the app can read.")
        } else {
            failure("refused", error_text(out))
        };
    }
    if all.contains("larger than max-filesize") {
        too_large(limits)
    } else if all.contains("does not pass filter") {
        failure("skipped", format!("Live, upcoming and longer than {} minutes: the app does not check such videos.", limits.minutes))
    } else if all.contains("age restricted") {
        failure("skipped", "This video is age-restricted; the app does not check it.")
    } else {
        failure("failed", "yt-dlp ended without delivering any audio.")
    }
}

fn dir_size(dir: &Path) -> u64 {
    let entries = std::fs::read_dir(dir).into_iter().flatten().flatten();
    entries.filter_map(|e| e.metadata().ok()).filter(|m| m.is_file()).map(|m| m.len()).sum()
}

fn fetch(
    tool: &Path,
    video_id: &str,
    dir: &Path,
    limits: Limits,
    is_cancelled: &dyn Fn() -> bool,
    on_progress: &dyn Fn(Progress),
) -> Result<PathBuf, Failure> {
    if !valid_video_id(video_id) {
        return Err(failure("failed", "Not a YouTube video ID."));
    }
    let url = format!("https://www.youtube.com/watch?v={video_id}");
    let (audio_dir, tool_temp) = (dir.join("audio"), dir.join("tool"));
    for d in [&audio_dir, &tool_temp] {
        std::fs::create_dir(d).map_err(|e| failure("failed", format!("Could not create a temporary folder: {e}")))?;
    }
    let mut command = tool_command(tool, &arguments(&url, limits), &tool_temp);
    command.current_dir(&audio_dir);
    let start = Instant::now();
    let mut shown = None;
    let out = run(command, |stdout| {
        if is_cancelled() {
            return Err(cancelled());
        }
        if start.elapsed() > limits.time {
            return Err(failure("timeout", format!("Fetching took longer than {}.", spoken_time(limits.time))));
        }
        if dir_size(&audio_dir) > limits.bytes {
            return Err(too_large(limits));
        }
        let percent = download_percent(&stdout.text());
        if percent != shown {
            shown = percent;
            on_progress(Progress { phase: "fetching", percent });
        }
        Ok(())
    })?;
    if is_cancelled() {
        return Err(cancelled());
    }
    if dir_size(&audio_dir) > limits.bytes {
        return Err(too_large(limits));
    }
    let audio = audio_dir.join("audio.m4a");
    match out.success && audio.symlink_metadata().is_ok_and(|m| m.is_file() && m.len() > 0) {
        true => Ok(audio),
        false => Err(no_audio_reason(&out, limits)),
    }
}

fn spoken_time(time: Duration) -> String {
    match time.as_secs() {
        s @ 0..=119 => format!("{s} seconds"),
        s => format!("{} minutes", s / 60),
    }
}

/// Sample ranges of the windows that cover a track of `length` samples.
fn windows(length: usize, sample_rate: usize) -> Vec<std::ops::Range<usize>> {
    let (window, min_last) = (WINDOW_SECONDS * sample_rate, MIN_LAST_WINDOW_SECONDS * sample_rate);
    let mut ranges: Vec<_> = (0..length).step_by(window).map(|s| s..length.min(s + window)).collect();
    if ranges.len() > 1 && ranges.last().is_some_and(|r| r.len() < min_last) {
        ranges.pop();
        ranges.last_mut().expect("one window is left").end = length;
    }
    ranges
}

/// Best candidates of every window first, then the second best, and so on, without repeats: the API
/// takes 64 per video, and a video can contain several tracks.
fn merge_candidates(by_window: &[Vec<String>]) -> Vec<String> {
    let depth = by_window.iter().map(Vec::len).max().unwrap_or(0);
    let mut merged: Vec<String> = Vec::new();
    for payload in (0..depth).flat_map(|rank| by_window.iter().filter_map(move |w| w.get(rank))) {
        if merged.len() < MAX_CANDIDATES && !merged.contains(payload) {
            merged.push(payload.clone());
        }
    }
    merged
}

/// `wmark::detect` for a whole video, window by window.
fn listen(audio: wmark::audio::Audio, is_cancelled: &dyn Fn() -> bool, on_progress: &dyn Fn(Progress)) -> Result<Report, Failure> {
    let unreadable = |e| failure("unreadable", format!("The audio could not be read: {e:#}"));
    on_progress(Progress { phase: "listening", percent: Some(0) });
    let fingerprint = wmark::audio::fingerprint(&audio).map_err(unreadable)?;
    let (duration, sample_rate, mono) = (audio.duration(), audio.sample_rate, audio.mono());
    drop(audio);
    let ranges = windows(mono.len(), sample_rate as usize);
    let mut by_window = Vec::new();
    for (i, range) in ranges.iter().enumerate() {
        if is_cancelled() {
            return Err(cancelled());
        }
        let copy = wmark::audio::resample(&mono[range.clone()], sample_rate, wmark::earmark::SR as u32).map_err(unreadable)?;
        let found = wmark::earmark::detect::detect(&copy);
        by_window.push(found.candidates.iter().map(|bits| wmark::earmark::hex_from_bits(bits)).collect());
        on_progress(Progress { phase: "listening", percent: Some((100 * (i + 1) / ranges.len()) as u8) });
    }
    if is_cancelled() {
        return Err(cancelled());
    }
    Ok(Report { candidates: merge_candidates(&by_window), fingerprint, duration })
}

/// Fetches, reads and forgets one video. The audio is gone from the disk before detection starts,
/// and on every way out (the temp folder deletes itself when dropped).
fn check_video(
    tool: &Path,
    video_id: &str,
    limits: Limits,
    is_cancelled: &dyn Fn() -> bool,
    on_progress: &dyn Fn(Progress),
) -> Result<Report, Failure> {
    if is_cancelled() {
        return Err(cancelled());
    }
    let dir = private_dir()?;
    on_progress(Progress { phase: "fetching", percent: None });
    let path = fetch(tool, video_id, dir.path(), limits, is_cancelled, on_progress)?;
    let decoded = wmark::audio::decode(&path);
    let place = dir.path().to_path_buf();
    dir.close().map_err(|e| failure("failed", format!("Could not delete the audio in {}: {e}", place.display())))?;
    let audio = decoded.map_err(|_| failure("unreadable", "The audio of this video could not be decoded."))?;
    listen(audio, is_cancelled, on_progress)
}

/// Removes what a crashed or killed app left behind. Younger folders may belong to a running one.
fn sweep_leftovers(temp: &Path, min_age: Duration) {
    for entry in std::fs::read_dir(temp).into_iter().flatten().flatten() {
        let ours = entry.file_name().to_str().is_some_and(|n| n.starts_with(TEMP_PREFIX));
        let age = entry.metadata().and_then(|m| m.modified()).ok().and_then(|t| t.elapsed().ok());
        if ours && age.is_some_and(|a| a >= min_age) {
            let _ = std::fs::remove_dir_all(entry.path());
        }
    }
}

// ---------------------------------------------------------------------------
// app state and commands

#[derive(Default, Serialize, Deserialize)]
struct Settings {
    /// Unix seconds when the user accepted the notice about YouTube's terms.
    consent_at: Option<u64>,
    /// A yt-dlp chosen in the file picker.
    tool: Option<PathBuf>,
}

fn settings_path(app: &AppHandle) -> Result<PathBuf, String> {
    Ok(app.path().app_config_dir().map_err(|e| e.to_string())?.join("youtube.json"))
}

fn load_settings(app: &AppHandle) -> Settings {
    let text = settings_path(app).ok().and_then(|p| std::fs::read_to_string(p).ok());
    text.and_then(|t| serde_json::from_str(&t).ok()).unwrap_or_default()
}

fn save_settings(app: &AppHandle, settings: &Settings) -> Result<(), String> {
    let path = settings_path(app)?;
    let text = serde_json::to_string(settings).map_err(|e| e.to_string())?;
    let write = || {
        std::fs::create_dir_all(path.parent().expect("a file in the config dir"))?;
        std::fs::write(&path, text)
    };
    write().map_err(|e: std::io::Error| format!("Could not save the setting: {e}"))
}

#[derive(Default)]
pub struct Youtube {
    /// One video at a time, also if the web view was reloaded in between.
    busy: Arc<Mutex<()>>,
    /// Jobs up to this number are cancelled. A number, not a flag: a cancel that overtakes its
    /// check still counts, and it never hits a later one.
    cancelled_up_to: Arc<AtomicU64>,
    /// The yt-dlp found by the last `youtube_status`.
    tool: Arc<Mutex<Option<PathBuf>>>,
}

#[derive(Serialize)]
pub struct Status {
    consent: bool,
    tool: Option<PathBuf>,
    version: Option<String>,
    /// Why a yt-dlp that is there cannot be used.
    problem: Option<String>,
    os: &'static str,
}

fn status(app: &AppHandle, state: &Youtube) -> Status {
    let settings = load_settings(app);
    let dirs: Vec<PathBuf> = path_dirs().into_iter().chain(usual_dirs()).collect();
    let mut status = Status { consent: settings.consent_at.is_some(), tool: None, version: None, problem: None, os: std::env::consts::OS };
    let chosen = settings.tool.filter(|t| is_program(t));
    for tool in chosen.into_iter().chain(find_programs(&dirs)) {
        // The standalone macOS build takes many seconds to unpack on its first start.
        match tool_version(&tool, Duration::from_secs(60)) {
            Ok(version) => {
                (status.tool, status.version, status.problem) = (Some(tool), Some(version), None);
                break;
            }
            Err(e) => status.problem = status.problem.or(Some(e.message)),
        }
    }
    *state.tool.lock().unwrap() = status.tool.clone();
    status
}

async fn blocking<T: Send + 'static>(work: impl FnOnce() -> T + Send + 'static) -> Result<T, String> {
    tauri::async_runtime::spawn_blocking(work).await.map_err(|e| e.to_string())
}

#[tauri::command]
pub async fn youtube_status(app: AppHandle) -> Result<Status, String> {
    blocking(move || status(&app, &app.state::<Youtube>())).await
}

#[tauri::command]
pub async fn youtube_consent(app: AppHandle) -> Result<(), String> {
    let now = SystemTime::now().duration_since(UNIX_EPOCH).map_or(0, |d| d.as_secs());
    save_settings(&app, &Settings { consent_at: Some(now), ..load_settings(&app) })
}

/// File picker for a yt-dlp in an unusual place. The path stays on this side of the web view.
#[tauri::command]
pub async fn youtube_pick_tool(app: AppHandle) -> Result<Status, String> {
    blocking(move || {
        let picked = app.dialog().file().set_title("Choose the yt-dlp program").blocking_pick_file();
        if let Some(path) = picked.and_then(|p| p.into_path().ok()) {
            if !is_program(&path) {
                return Err(format!("{} is not a program.", path.display()));
            }
            tool_version(&path, Duration::from_secs(60)).map_err(|e| e.message)?;
            save_settings(&app, &Settings { tool: Some(path), ..load_settings(&app) })?;
        }
        Ok(status(&app, &app.state::<Youtube>()))
    })
    .await?
}

#[tauri::command]
pub async fn youtube_check(app: AppHandle, state: State<'_, Youtube>, video_id: String, job: u64) -> Result<Report, Failure> {
    if load_settings(&app).consent_at.is_none() {
        return Err(failure("consent", "Please confirm the notice about YouTube's terms first."));
    }
    let Some(tool) = state.tool.lock().unwrap().clone() else {
        return Err(failure("tool", "yt-dlp was not found."));
    };
    let (busy, cancelled_up_to) = (state.busy.clone(), state.cancelled_up_to.clone());
    let work = move || {
        let _one_at_a_time = busy.lock().unwrap_or_else(|e| e.into_inner());
        let is_cancelled = || cancelled_up_to.load(Ordering::SeqCst) >= job;
        let on_progress = |progress| {
            let _ = app.emit("youtube-progress", serde_json::json!({ "job": job, "progress": progress }));
        };
        check_video(&tool, &video_id, LIMITS, &is_cancelled, &on_progress)
    };
    blocking(work).await.map_err(|e| failure("failed", e))?
}

#[tauri::command]
pub fn youtube_cancel(state: State<'_, Youtube>, job: u64) {
    state.cancelled_up_to.fetch_max(job, Ordering::SeqCst);
}

/// Save dialog for the result list. Returns the path, or nothing if the user closed the dialog.
#[tauri::command]
pub async fn youtube_save_csv(app: AppHandle, csv: String) -> Result<Option<PathBuf>, String> {
    blocking(move || {
        let dialog = app.dialog().file().set_title("Export results").set_file_name("earmark-youtube.csv");
        let Some(path) = dialog.add_filter("CSV", &["csv"]).blocking_save_file().and_then(|p| p.into_path().ok()) else {
            return Ok(None);
        };
        std::fs::write(&path, csv).map_err(|e| format!("Could not save {}: {e}", path.display()))?;
        Ok(Some(path))
    })
    .await?
}

pub fn on_start() {
    std::thread::spawn(|| sweep_leftovers(&std::env::temp_dir(), Duration::from_secs(3600)));
}

/// The window is closed: stop a running fetch and give it a moment to delete its audio.
pub fn on_exit(app: &AppHandle) {
    let state = app.state::<Youtube>();
    state.cancelled_up_to.store(u64::MAX, Ordering::SeqCst);
    let end = Instant::now() + Duration::from_secs(5);
    while Instant::now() < end && matches!(state.busy.try_lock(), Err(std::sync::TryLockError::WouldBlock)) {
        std::thread::sleep(Duration::from_millis(50));
    }
}

#[cfg(all(test, unix))]
#[path = "youtube_tests.rs"]
mod tests;
