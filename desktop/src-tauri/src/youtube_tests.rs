//! No network: e2e/fake-yt-dlp.sh stands in for yt-dlp and copies local M4A files. Making those
//! needs ffmpeg on PATH (test only; the app does not use it).

use super::*;
use std::sync::OnceLock;

const PAYLOAD: &str = "a1b2c3d4e5f60718293a4b5c";
const TEST_LIMITS: Limits = Limits { bytes: 20_000_000, minutes: 60, time: Duration::from_secs(30) };

/// Chords with harmonics and noise: every band the engine uses carries energy.
fn music(seconds: usize) -> Vec<Vec<f32>> {
    let chords = [[220.0, 277.18, 329.63], [196.0, 246.94, 293.66], [174.61, 220.0, 261.63], [164.81, 207.65, 246.94]];
    let mut noise = 0x9e37_79b9_7f4a_7c15u64;
    let sample = |i: usize| {
        let t = i as f32 / 44_100.0;
        let chord: [f32; 3] = chords[(t / 2.0) as usize % chords.len()];
        noise ^= noise << 13;
        noise ^= noise >> 7;
        noise ^= noise << 17;
        let hiss = (noise >> 40) as f32 / (1u64 << 23) as f32 - 1.0;
        let tone: f32 = chord.iter().flat_map(|f| (1..=6).map(move |h| (std::f32::consts::TAU * f * h as f32 * t).sin() / h as f32)).sum();
        tone * 0.08 * (-(t % 0.5) * 4.0).exp() + 0.04 * hiss
    };
    let mono: Vec<f32> = (0..seconds * 44_100).map(sample).collect();
    vec![mono.clone(), mono]
}

/// AAC 128 kbit/s in a fragmented M4A, the form in which YouTube serves it.
fn write_m4a(wavs: &[&Path], m4a: &Path) {
    let mut ffmpeg = Command::new("ffmpeg");
    ffmpeg.args(["-v", "error", "-y"]);
    for wav in wavs {
        ffmpeg.arg("-i").arg(wav);
    }
    let concat = format!("concat=n={}:v=0:a=1", wavs.len());
    ffmpeg.args(["-filter_complex", &concat, "-c:a", "aac", "-b:a", "128k"]);
    ffmpeg.args(["-movflags", "+dash+frag_keyframe+empty_moov+default_base_moof", "-frag_duration", "5000000"]);
    assert!(ffmpeg.arg(m4a).status().expect("the tests need ffmpeg").success());
}

/// marked.m4a, plain.m4a and late.m4a (130 s without a mark, then a marked track), made once.
fn audio_files() -> &'static Path {
    static DIR: OnceLock<tempfile::TempDir> = OnceLock::new();
    let dir = DIR.get_or_init(|| {
        let dir = tempfile::Builder::new().prefix("earmark-fixtures-").tempdir().unwrap();
        let file = |name: &str| dir.path().join(name);
        wmark::audio::write(&file("plain.wav"), &music(20), 44_100, 16).unwrap();
        wmark::audio::write(&file("long.wav"), &music(130), 44_100, 16).unwrap();
        assert!(wmark::embed(&file("plain.wav"), &file("marked.wav"), PAYLOAD).unwrap().verified);
        write_m4a(&[&file("plain.wav")], &file("plain.m4a"));
        write_m4a(&[&file("marked.wav")], &file("marked.m4a"));
        write_m4a(&[&file("long.wav"), &file("marked.wav"), &file("marked.wav")], &file("late.m4a"));
        dir
    });
    dir.path()
}

/// A folder with the fake yt-dlp and the audio it hands out.
struct Fake(tempfile::TempDir);

impl Fake {
    fn new() -> Self {
        let dir = tempfile::Builder::new().prefix("earmark-fake-").tempdir().unwrap();
        let script = Path::new(env!("CARGO_MANIFEST_DIR")).join("../e2e/fake-yt-dlp.sh");
        std::os::unix::fs::symlink(script, dir.path().join("yt-dlp")).unwrap();
        for name in ["marked.m4a", "plain.m4a"] {
            std::os::unix::fs::symlink(audio_files().join(name), dir.path().join(name)).unwrap();
        }
        Fake(dir)
    }

    fn tool(&self) -> PathBuf {
        self.0.path().join("yt-dlp")
    }

    fn read(&self, name: &str) -> String {
        std::fs::read_to_string(self.0.path().join(name)).unwrap_or_default()
    }

    fn fetch(&self, id: &str, limits: Limits, is_cancelled: &dyn Fn() -> bool) -> Result<PathBuf, Failure> {
        let dir = private_dir().unwrap();
        fetch(&self.tool(), id, dir.path(), limits, is_cancelled, &|_| ())
    }

    fn check(&self, id: &str) -> Result<Report, Failure> {
        check_video(&self.tool(), id, TEST_LIMITS, &|| false, &|_| ())
    }
}

fn process_runs(pid: &str) -> bool {
    // A killed process may stay a zombie until its new parent collects it.
    let stat = std::fs::read_to_string(format!("/proc/{}/stat", pid.trim())).unwrap_or_default();
    !stat.is_empty() && !stat.contains(") Z ")
}

#[test]
fn video_ids() {
    for good in ["dQw4w9WgXcQ", "-_abcDEF123", "-----------"] {
        assert!(valid_video_id(good), "{good}");
    }
    for bad in ["", "short", "dQw4w9WgXcQQ", "dQw4w9WgXc&", "../../../ab", "dQw4w9WgXc\n", "ä2345678901", "dQw4w9 gXcQ"] {
        assert!(!valid_video_id(bad), "{bad}");
    }
    let fake = Fake::new();
    assert!(fake.check("--exec=evil").is_err());
    assert_eq!(fake.read("calls.log"), "", "an invalid ID never reaches the program");
}

#[test]
fn reads_the_mark_from_m4a() {
    let fake = Fake::new();
    let steps = Mutex::new(Vec::new());
    let report = check_video(&fake.tool(), "-okMarked01", TEST_LIMITS, &|| false, &|p| steps.lock().unwrap().push((p.phase, p.percent))).unwrap();
    assert_eq!(report.candidates.iter().position(|c| c == PAYLOAD), Some(0));
    assert!((report.duration - 20.0).abs() < 0.2, "{}", report.duration);
    assert!(report.fingerprint.len() > 100);
    let steps = steps.into_inner().unwrap();
    assert!(steps.contains(&("fetching", Some(50))) && steps.contains(&("listening", Some(100))), "{steps:?}");

    let calls = fake.read("calls.log");
    let args: Vec<&str> = calls.trim_end().split('\t').collect();
    assert_eq!(args[args.len() - 2..], ["--", "https://www.youtube.com/watch?v=-okMarked01"]);
    assert_eq!(args[..2], ["--ignore-config", "--no-playlist"]);
}

#[test]
fn unmarked_audio_does_not_carry_the_payload() {
    let report = Fake::new().check("noMark00001").unwrap();
    assert!(!report.candidates.iter().any(|c| c == PAYLOAD));
}

#[test]
fn finds_a_track_late_in_the_video() {
    let audio = wmark::audio::decode(&audio_files().join("late.m4a")).unwrap();
    let report = listen(audio, &|| false, &|_| ()).unwrap();
    assert!(report.candidates.iter().any(|c| c == PAYLOAD));
    assert!(report.candidates.len() <= MAX_CANDIDATES);
}

#[test]
fn failures_are_explained() {
    let fake = Fake::new();
    for (id, kind, words) in [
        ("refused0001", "refused", "not a bot."),
        ("gone0000001", "refused", "Video unavailable"),
        ("noM4a000001", "no-m4a", "no M4A/AAC audio"),
        ("maxSize0001", "too-large", "limit of"),
        ("quickBig001", "too-large", "limit of"),
        ("live0000001", "skipped", "Live"),
        ("adult000001", "skipped", "age-restricted"),
        ("empty000001", "failed", "without delivering"),
        ("damaged0001", "unreadable", "could not be decoded"),
    ] {
        let f = fake.check(id).unwrap_err();
        assert_eq!(f.kind, kind, "{id}: {}", f.message);
        assert!(f.message.contains(words), "{id}: {}", f.message);
        assert!(!f.message.contains("cookies") && !f.message.contains(id), "{id}: {}", f.message);
    }
}

#[test]
fn oversized_output_is_stopped() {
    let start = Instant::now();
    let f = Fake::new().fetch("tooBig00001", TEST_LIMITS, &|| false).unwrap_err();
    assert_eq!(f.kind, "too-large");
    assert!(start.elapsed() < Duration::from_secs(20));
}

#[test]
fn timeout_kills_the_process_tree() {
    let fake = Fake::new();
    let f = fake.fetch("slow0000001", Limits { time: Duration::from_secs(2), ..TEST_LIMITS }, &|| false).unwrap_err();
    assert_eq!((f.kind, f.message.as_str()), ("timeout", "Fetching took longer than 2 seconds."));
    let pid = fake.read("slow0000001.pid");
    assert!(!pid.is_empty() && !process_runs(&pid), "the child of yt-dlp still runs");
}

#[test]
fn cancel_kills_the_process_tree_and_deletes_the_audio() {
    let fake = Fake::new();
    let dir = private_dir().unwrap();
    let place = dir.path().to_path_buf();
    let pid_file = fake.0.path().join("slow0000002.pid");
    let start = Instant::now();
    let is_cancelled = || std::fs::read_to_string(&pid_file).is_ok_and(|p| p.ends_with('\n'));
    let f = fetch(&fake.tool(), "slow0000002", &place, TEST_LIMITS, &is_cancelled, &|_| ()).unwrap_err();
    assert_eq!(f.kind, "cancelled");
    assert!(start.elapsed() < Duration::from_secs(10));
    assert!(!process_runs(&fake.read("slow0000002.pid")));
    assert!(place.join("audio/audio.m4a").exists(), "there was partial audio to delete");
    drop(dir);
    assert!(!place.exists());
}

#[test]
fn cancel_before_the_start_runs_nothing() {
    let fake = Fake::new();
    let f = check_video(&fake.tool(), "okMarked001", TEST_LIMITS, &|| true, &|_| ()).unwrap_err();
    assert_eq!(f.kind, "cancelled");
    assert_eq!(fake.read("calls.log"), "");
}

#[test]
fn temp_folder_is_private() {
    use std::os::unix::fs::PermissionsExt;
    assert_eq!(private_dir().unwrap().path().metadata().unwrap().permissions().mode() & 0o777, 0o700);
}

#[test]
fn leftovers_of_a_crash_are_swept() {
    let temp = tempfile::tempdir().unwrap();
    let (ours, other) = (temp.path().join("earmark-youtube-old"), temp.path().join("something-else"));
    for d in [&ours, &other] {
        std::fs::create_dir_all(d.join("audio")).unwrap();
    }
    sweep_leftovers(temp.path(), Duration::from_secs(3600));
    assert!(ours.exists(), "a young folder may belong to a running app");
    sweep_leftovers(temp.path(), Duration::ZERO);
    assert!(!ours.exists() && other.exists());
}

#[test]
fn finds_and_verifies_the_program() {
    let fake = Fake::new();
    let empty = tempfile::tempdir().unwrap();
    std::fs::write(empty.path().join("yt-dlp"), "not executable").unwrap();
    let dirs = [empty.path().to_path_buf(), fake.0.path().to_path_buf()];
    assert_eq!(find_programs(&dirs), [fake.tool()]);
    assert_eq!(tool_version(&fake.tool(), Duration::from_secs(10)).unwrap(), "2026.12.12");
    assert_eq!(tool_version(Path::new("/bin/echo"), Duration::from_secs(10)).unwrap_err().kind, "tool");
}

#[test]
fn windows_cover_everything() {
    assert!(windows(0, 10).is_empty());
    assert_eq!(windows(500, 10), [0..500]);
    assert_eq!(windows(1300, 10), [0..1300]);
    assert_eq!(windows(1500, 10), [0..1200, 1200..1500]);
}

#[test]
fn candidates_are_interleaved() {
    let w = |names: &[&str]| names.iter().map(|s| s.to_string()).collect::<Vec<_>>();
    assert_eq!(merge_candidates(&[w(&["a", "b", "c"]), w(&["d", "a"])]), ["a", "d", "b", "c"]);
    let many: Vec<_> = (0..30).map(|i| (0..64).map(|k| format!("{i}-{k}")).collect()).collect();
    let merged = merge_candidates(&many);
    assert_eq!(merged.len(), 64);
    assert!((0..30).all(|i| merged.contains(&format!("{i}-0"))));
}

#[test]
fn percent_from_partial_output() {
    assert_eq!(download_percent("earmark-progress 50 200\nearmark-progress 1"), Some(25));
    assert_eq!(download_percent("earmark-progress 50 NA\n"), None);
    assert_eq!(download_percent(""), None);
}
