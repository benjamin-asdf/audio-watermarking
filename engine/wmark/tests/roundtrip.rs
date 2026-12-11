//! Embed/detect roundtrips through the library API on a generated signal, so no corpus is needed.
//! Attacks done in Rust: gain + noise, a cropped clip, resampling to 48 kHz. The MP3 attack needs
//! ffmpeg on PATH and is skipped (with a note on stderr) without it; tests/e2e.sh covers more
//! formats and codecs on real music.

use std::path::{Path, PathBuf};
use std::process::Command;
use wmark::audio;

const PAYLOAD: &str = "a1b2c3d4e5f60718293a4b5c";
const SR: u32 = 44_100;
const SECONDS: f64 = 20.0;

/// A per-test scratch directory, removed on drop.
struct Scratch(PathBuf);

impl Scratch {
    fn new(name: &str) -> Self {
        let d = std::env::temp_dir().join(format!("wmark-roundtrip-{}-{name}", std::process::id()));
        let _ = std::fs::remove_dir_all(&d);
        std::fs::create_dir_all(&d).unwrap();
        Scratch(d)
    }

    fn path(&self, file: &str) -> PathBuf {
        self.0.join(file)
    }
}

impl Drop for Scratch {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.0);
    }
}

/// Deterministic xorshift noise in [-1, 1].
struct Noise(u64);

impl Noise {
    fn next(&mut self) -> f32 {
        self.0 ^= self.0 << 13;
        self.0 ^= self.0 >> 7;
        self.0 ^= self.0 << 17;
        (self.0 >> 40) as f32 / (1u64 << 23) as f32 - 1.0
    }
}

/// Music-like stereo signal: a chord that changes every 2 s with harmonics and a decaying
/// envelope per note, plus broadband noise, so every band the engine uses carries energy.
fn music_like() -> Vec<Vec<f32>> {
    let chords = [[220.0, 277.18, 329.63], [196.0, 246.94, 293.66], [174.61, 220.0, 261.63], [164.81, 207.65, 246.94]];
    let n = (SECONDS * SR as f64) as usize;
    let mut noise = Noise(0x9e37_79b9_7f4a_7c15);
    let mut l = Vec::with_capacity(n);
    let mut r = Vec::with_capacity(n);
    for i in 0..n {
        let t = i as f32 / SR as f32;
        let chord = chords[(t / 2.0) as usize % chords.len()];
        let env = (-(t % 0.5) * 4.0).exp();
        let tone: f32 = chord.iter().flat_map(|f| (1..=6).map(move |h| (f, h as f32)))
            .map(|(f, h)| (std::f32::consts::TAU * f * h * t).sin() / h)
            .sum::<f32>() * 0.08 * env;
        l.push(tone + 0.04 * noise.next());
        r.push(0.9 * tone + 0.04 * noise.next());
    }
    vec![l, r]
}

fn write_source(dir: &Scratch) -> PathBuf {
    let src = dir.path("src.wav");
    audio::write(&src, &music_like(), SR, 16).unwrap();
    src
}

fn rank_of(input: &Path) -> Option<usize> {
    wmark::detect(input).unwrap().candidates.iter().find(|c| c.payload == PAYLOAD).map(|c| c.rank)
}

/// Decodes `input`, applies `attack` to every channel at the given sample rate, writes a WAV.
fn attacked(input: &Path, output: &Path, attack: impl Fn(&[f32], u32) -> (Vec<f32>, u32)) -> PathBuf {
    let a = audio::decode(input).unwrap();
    let out: Vec<(Vec<f32>, u32)> = a.channels.iter().map(|c| attack(c, a.sample_rate)).collect();
    let sr = out[0].1;
    audio::write(output, &out.into_iter().map(|(c, _)| c).collect::<Vec<_>>(), sr, 16).unwrap();
    output.to_path_buf()
}

#[test]
fn embed_reports_and_detects_lossless() {
    let dir = Scratch::new("lossless");
    let src = write_source(&dir);
    for out in ["marked.flac", "marked.wav"] {
        let marked = dir.path(out);
        let r = wmark::embed(&src, &marked, &PAYLOAD.to_ascii_uppercase()).unwrap();
        assert!(r.verified, "{out}");
        assert_eq!(r.payload, PAYLOAD, "payload is normalised to lower case");
        assert_eq!(r.sha256.len(), 64);
        assert!(!r.fingerprint.is_empty());
        assert!((r.duration - SECONDS).abs() < 0.01, "duration {}", r.duration);
        // Adaptive strength: the lowest step that reaches the pilot target, or the maximum.
        use wmark::earmark::embed::{PILOT_Z_TARGET, STRENGTHS};
        let target = PILOT_Z_TARGET * ((SECONDS * 44_100.0 / (4 * wmark::earmark::BLOCK) as f64) as f32).sqrt().min(1.0);
        assert!(STRENGTHS.contains(&r.strength), "strength {}", r.strength);
        assert!(r.pilot_z >= target || r.strength == STRENGTHS[STRENGTHS.len() - 1], "strength {} pilot z {}", r.strength, r.pilot_z);

        let a = audio::decode(&marked).unwrap();
        assert_eq!((a.sample_rate, a.channels.len(), a.bits), (SR, 2, Some(16)), "{out} keeps format");
        assert_eq!(rank_of(&marked), Some(1), "{out}");
    }
}

#[test]
fn survives_gain_noise_crop_and_resampling() {
    let dir = Scratch::new("attacks");
    let src = write_source(&dir);
    let marked = dir.path("marked.flac");
    assert!(wmark::embed(&src, &marked, PAYLOAD).unwrap().verified);

    let gain_noise = attacked(&marked, &dir.path("gain-noise.wav"), |c, sr| {
        let mut n = Noise(7);
        (c.iter().map(|x| 0.5 * x + 0.003 * n.next()).collect(), sr)
    });
    // 12 s from 3.7 s on: starts off the 6 s mark period and holds two periods.
    let crop = attacked(&marked, &dir.path("crop.wav"), |c, sr| {
        let start = (3.7 * sr as f64) as usize;
        (c[start..start + 12 * sr as usize].to_vec(), sr)
    });
    let resampled = attacked(&marked, &dir.path("48k.wav"), |c, sr| (audio::resample(c, sr, 48_000).unwrap(), 48_000));

    for clip in [gain_noise, crop, resampled] {
        assert_eq!(rank_of(&clip), Some(1), "{}", clip.display());
    }
}

#[test]
fn survives_mp3() {
    if Command::new("ffmpeg").arg("-version").output().is_err() {
        eprintln!("survives_mp3: skipped, ffmpeg not on PATH");
        return;
    }
    let dir = Scratch::new("mp3");
    let src = write_source(&dir);
    let marked = dir.path("marked.flac");
    assert!(wmark::embed(&src, &marked, PAYLOAD).unwrap().verified);
    let clip = dir.path("clip.mp3");
    let ok = Command::new("ffmpeg").args(["-nostdin", "-v", "error", "-y", "-i"]).arg(&marked)
        .args(["-b:a", "128k"]).arg(&clip).status().unwrap().success();
    assert!(ok, "ffmpeg mp3 encode");
    assert_eq!(rank_of(&clip), Some(1));
}

#[test]
fn unmarked_audio_does_not_yield_the_payload() {
    let dir = Scratch::new("unmarked");
    assert_eq!(rank_of(&write_source(&dir)), None);
}

#[test]
fn rejects_lossy_output_and_bad_payloads() {
    let dir = Scratch::new("reject");
    let src = write_source(&dir);
    let err = wmark::embed(&src, &dir.path("o.mp3"), PAYLOAD).unwrap_err();
    assert!(err.to_string().contains("lossless"), "{err}");
    assert!(!dir.path("o.mp3").exists());
    for bad in ["0123", "0123456789abcdef0123456g", "1f2e3d4c5b6a79880123456789abcdef"] {
        let err = wmark::embed(&src, &dir.path("o.flac"), bad).unwrap_err();
        assert!(err.to_string().contains("hex digits"), "{bad}: {err}");
    }
}
