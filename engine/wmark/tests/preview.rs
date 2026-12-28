//! MP3 previews through the library API: channel layouts, sample rates, silence and tiny files.
//! That the mark survives on real music is checked in tests/e2e.sh.
#![cfg(feature = "preview")]

use std::path::PathBuf;
use wmark::{audio, preview};

fn scratch(name: &str) -> PathBuf {
    let d = std::env::temp_dir().join(format!("wmark-preview-{}-{name}", std::process::id()));
    std::fs::create_dir_all(&d).unwrap();
    d
}

/// Previews a generated file and returns the report with the decoded MP3.
fn preview_of(name: &str, channels: &[Vec<f32>], rate: u32) -> (preview::PreviewReport, audio::Audio) {
    let d = scratch(name);
    let (wav, mp3) = (d.join("in.wav"), d.join("out.mp3"));
    audio::write(&wav, channels, rate, 16).unwrap();
    let report = preview::preview(&wav, &mp3).unwrap_or_else(|e| panic!("{name}: {e:#}"));
    let decoded = audio::decode(&mp3).unwrap_or_else(|e| panic!("{name}: {e:#}"));
    std::fs::remove_dir_all(&d).unwrap();
    (report, decoded)
}

fn tone(n: usize, rate: u32, hz: f32) -> Vec<f32> {
    (0..n).map(|i| (i as f32 * hz * std::f32::consts::TAU / rate as f32).sin() * 0.5).collect()
}

#[test]
fn rates_and_channels() {
    for (rate, want) in [(44_100, 44_100), (48_000, 48_000), (96_000, 48_000), (88_200, 44_100), (32_000, 32_000), (22_050, 44_100), (8_000, 48_000)] {
        for ch in [1usize, 2, 6] {
            let n = rate as usize * 2;
            let input: Vec<Vec<f32>> = (0..ch).map(|_| tone(n, rate, 440.0)).collect();
            let (report, mp3) = preview_of(&format!("{rate}-{ch}"), &input, rate);
            assert_eq!((mp3.sample_rate, mp3.channels.len()), (want, if ch == 2 { 2 } else { 1 }), "{rate} Hz, {ch} channels");
            assert!((report.duration - 2.0).abs() < 1e-9);
            assert!((mp3.duration() - 2.0).abs() < 0.12, "{rate} Hz, {ch} channels: {} s", mp3.duration());
            assert_eq!(report.peaks.len(), preview::PEAKS);
            // The tone keeps its level and pitch (zero crossings) in the middle of the file.
            let mid = &mp3.channels[0][want as usize / 2..want as usize * 3 / 2];
            let peak = mid.iter().fold(0f32, |m, s| m.max(s.abs()));
            let ups = mid.windows(2).filter(|w| w[0] < 0.0 && w[1] >= 0.0).count();
            assert!((peak - 0.5).abs() < 0.05, "{rate} Hz, {ch} channels: peak {peak}");
            assert!((439..=441).contains(&ups), "{rate} Hz, {ch} channels: {ups} Hz");
        }
    }
}

#[test]
fn stereo_sides_stay_apart() {
    let (_, mp3) = preview_of("sides", &[tone(88_200, 44_100, 440.0), vec![0.0; 88_200]], 44_100);
    let level = |c: &[f32]| c[22_050..66_150].iter().fold(0f32, |m, s| m.max(s.abs()));
    assert!(level(&mp3.channels[0]) > 0.45 && level(&mp3.channels[1]) < 0.02);
}

#[test]
fn silence_and_tiny_files() {
    let (report, mp3) = preview_of("silence", &vec![vec![0.0; 44_100]; 2], 44_100);
    assert_eq!(report.peaks, vec![0.0; preview::PEAKS]);
    assert!(mp3.channels.iter().flatten().all(|s| s.abs() < 1e-3));
    for rate in [44_100, 48_000, 96_000] {
        for n in [1, 2, 100, 799, 1151, 1153] {
            let (report, mp3) = preview_of(&format!("tiny-{rate}-{n}"), &[tone(n, rate, 1000.0)], rate);
            assert_eq!(report.peaks.len(), preview::PEAKS);
            assert!(mp3.duration() >= report.duration, "{n} samples at {rate} Hz");
        }
    }
}

#[test]
fn refuses_other_outputs_and_empty_input() {
    let d = scratch("errors");
    let wav = d.join("in.wav");
    audio::write(&wav, &[tone(1000, 44_100, 440.0)], 44_100, 16).unwrap();
    assert!(preview::preview(&wav, &d.join("out.wav")).unwrap_err().to_string().contains(".mp3"));
    audio::write(&wav, &[vec![]], 44_100, 16).unwrap();
    assert!(preview::preview(&wav, &d.join("out.mp3")).is_err());
    assert!(!d.join("out.mp3").exists());
    std::fs::remove_dir_all(&d).unwrap();
}
