//! `wmark pcm`: rate, downmix, level and the 10-minute limit.

use wmark::{audio, pcm};

fn pcm_of(name: &str, channels: &[Vec<f32>], rate: u32) -> (pcm::PcmReport, Vec<i16>) {
    let dir = std::env::temp_dir().join(format!("wmark-pcm-{}-{name}", std::process::id()));
    std::fs::create_dir_all(&dir).unwrap();
    let (wav, out) = (dir.join("in.wav"), dir.join("out.pcm"));
    audio::write(&wav, channels, rate, 16).unwrap();
    let report = pcm::write_pcm(&wav, &out).unwrap_or_else(|e| panic!("{name}: {e:#}"));
    let bytes = std::fs::read(&out).unwrap();
    std::fs::remove_dir_all(&dir).unwrap();
    (report, bytes.chunks(2).map(|b| i16::from_le_bytes([b[0], b[1]])).collect())
}

#[test]
fn rate_level_and_downmix() {
    for (rate, channels) in [(44_100u32, 1usize), (44_100, 2), (48_000, 2), (96_000, 1)] {
        let tone: Vec<f32> = (0..rate * 2).map(|i| (i as f32 * 440.0 * std::f32::consts::TAU / rate as f32).sin() * 0.5).collect();
        let (report, samples) = pcm_of(&format!("{rate}-{channels}"), &vec![tone; channels], rate);
        assert_eq!((report.sample_rate, report.truncated, samples.len()), (44_100, false, 88_200), "{rate} Hz, {channels} ch");
        let middle = &samples[22_050..66_150];
        let peak = middle.iter().map(|s| s.abs()).max().unwrap();
        let ups = middle.windows(2).filter(|w| w[0] < 0 && w[1] >= 0).count();
        assert!((16_000..16_800).contains(&peak), "{rate} Hz, {channels} ch: peak {peak}");
        assert!((439..=441).contains(&ups), "{rate} Hz, {channels} ch: {ups} Hz");
    }
}

#[test]
fn long_files_are_cut() {
    let (report, samples) = pcm_of("long", &[vec![0.1; 8_000 * 700]], 8_000);
    assert!(report.truncated);
    assert_eq!((report.duration, samples.len()), (600.0, 600 * 44_100));
}
