//! Compressed previews for web players: MP3 from any supported input, plus waveform peaks.
//!
//! LAME (LGPL, compatible with our AGPL) through `mp3lame-encoder`, which brings the C sources and
//! compiles them with the `cc` crate: no system library and no autotools. Behind the cargo feature
//! `preview` (on by default); the desktop app builds without it.

use crate::audio;
use anyhow::{anyhow, bail, Context, Result};
use mp3lame_encoder::{max_required_buffer_size, Bitrate, Builder, DualPcm, FlushGap, Mode, MonoPcm, Quality};
use serde::Serialize;
use std::path::{Path, PathBuf};

/// Number of waveform values in a report, whatever the length of the track.
pub const PEAKS: usize = 800;

#[derive(Debug, Serialize)]
pub struct PreviewReport {
    pub output: PathBuf,
    /// Seconds of the input; players that read the LAME tag play exactly this long.
    pub duration: f64,
    /// 800 values from 0 to 1, relative to the loudest one; all 0 for silence.
    pub peaks: Vec<f64>,
}

/// MP3 sample rate for a source rate: kept at 32, 44.1 and 48 kHz (MPEG-1), otherwise the nearer
/// relative of the two common ones (88.2 → 44.1, 96 → 48).
fn mp3_rate(rate: u32) -> u32 {
    match rate {
        32_000 | 44_100 | 48_000 => rate,
        r if r % 11_025 == 0 => 44_100,
        _ => 48_000,
    }
}

/// Largest absolute sample per section over all channels, divided by the largest of all. Sections
/// of a file with fewer samples than sections repeat samples, so there is always the same number.
fn peaks(channels: &[Vec<f32>]) -> Vec<f64> {
    let n = channels[0].len();
    let raw: Vec<f32> = (0..PEAKS)
        .map(|i| {
            let from = i * n / PEAKS;
            let to = ((i + 1) * n / PEAKS).max(from + 1);
            channels.iter().flat_map(|c| &c[from..to]).fold(0f32, |m, s| m.max(s.abs()))
        })
        .collect();
    let top = raw.iter().fold(0f32, |m, &p| m.max(p));
    raw.iter().map(|&p| if top > 0.0 { (p as f64 / top as f64 * 1000.0).round() / 1000.0 } else { 0.0 }).collect()
}

/// One or two channels at an MPEG-1 rate, as a complete MP3 file with the LAME info tag. Constant
/// 128 kbit/s joint stereo or 64 kbit/s mono, so players can seek without an index.
fn mp3(channels: &[Vec<f32>], sample_rate: u32) -> Result<Vec<u8>> {
    let stereo = channels.len() == 2;
    let mut builder = Builder::new().ok_or_else(|| anyhow!("mp3 encoder: out of memory"))?;
    let setup = |e| anyhow!("mp3 encoder setup: {e}");
    builder.set_num_channels(channels.len() as u8).map_err(setup)?;
    builder.set_sample_rate(sample_rate).map_err(setup)?;
    builder.set_brate(if stereo { Bitrate::Kbps128 } else { Bitrate::Kbps64 }).map_err(setup)?;
    builder.set_mode(if stereo { Mode::JointStereo } else { Mode::Mono }).map_err(setup)?;
    builder.set_quality(Quality::Good).map_err(setup)?;
    let mut encoder = builder.build().map_err(setup)?;

    let mut out = Vec::new();
    let failed = |e| anyhow!("mp3 encode: {e}");
    let block = 65_536;
    for from in (0..channels[0].len()).step_by(block) {
        let to = (from + block).min(channels[0].len());
        out.reserve(max_required_buffer_size(to - from));
        if stereo {
            encoder.encode_to_vec(DualPcm { left: &channels[0][from..to], right: &channels[1][from..to] }, &mut out)
        } else {
            encoder.encode_to_vec(MonoPcm(&channels[0][from..to]), &mut out)
        }
        .map_err(failed)?;
    }
    out.reserve(max_required_buffer_size(0));
    encoder.flush_to_vec::<FlushGap>(&mut out).map_err(failed)?;

    // LAME starts the stream with an empty frame reserved for its info tag (exact length, encoder
    // delay); the finished tag has the same size and goes over it.
    let mut tag = Vec::with_capacity(encoder.lame_tag_size());
    if encoder.lame_tag_encode_to_vec(&mut tag).is_some() && tag.len() <= out.len() {
        out[..tag.len()].copy_from_slice(&tag);
    }
    Ok(out)
}

/// Writes `input` (any supported format) as an MP3 preview. The mark, if there is one, stays
/// readable. More than two channels become mono, the mix the detector uses.
pub fn preview(input: &Path, output: &Path) -> Result<PreviewReport> {
    if !output.extension().is_some_and(|e| e.eq_ignore_ascii_case("mp3")) {
        bail!("preview output must be .mp3, got {}", output.display());
    }
    let mut src = audio::decode(input)?;
    if src.channels.len() > 2 {
        src.channels = vec![src.mono()];
    }
    // Float files can hold anything; the encoder gets what a player would play.
    for s in src.channels.iter_mut().flatten() {
        *s = if s.is_finite() { s.clamp(-1.0, 1.0) } else { 0.0 };
    }
    let rate = mp3_rate(src.sample_rate);
    let resampled = src.channels.iter().map(|c| audio::resample(c, src.sample_rate, rate)).collect::<Result<Vec<_>>>()?;
    std::fs::write(output, mp3(&resampled, rate)?).with_context(|| format!("cannot write {}", output.display()))?;
    Ok(PreviewReport { output: output.to_path_buf(), duration: src.duration(), peaks: peaks(&src.channels) })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn peaks_are_normalised_and_always_800() {
        let quiet_then_loud: Vec<f32> = (0..8000).map(|i| if i < 4000 { 0.1 } else { -0.5 }).collect();
        let p = peaks(&[vec![0.0; 8000], quiet_then_loud]);
        assert_eq!((p.len(), p[0], p[399], p[400], p[799]), (PEAKS, 0.2, 0.2, 1.0, 1.0));
        assert_eq!(peaks(&[vec![0.3]]), vec![1.0; PEAKS]);
        assert_eq!(peaks(&[vec![0.0; 10]]), vec![0.0; PEAKS]);
    }

    #[test]
    fn mp3_rates() {
        let rates = [8_000, 22_050, 32_000, 44_100, 48_000, 88_200, 96_000, 192_000];
        assert_eq!(rates.map(mp3_rate), [48_000, 44_100, 32_000, 44_100, 48_000, 44_100, 48_000, 48_000]);
    }
}
