//! Plain samples for the analysis service (`tagger/`): it never parses audio files itself, so it
//! accepts exactly what marking accepts and needs no decoder of its own.

use crate::audio;
use anyhow::{Context, Result};
use serde::Serialize;
use std::path::Path;

pub const RATE: u32 = 44_100;

/// Longer tracks are analysed by their first 10 minutes: memory stays bounded for whole albums.
pub const MAX_SECONDS: f64 = 600.0;

#[derive(Debug, Serialize)]
pub struct PcmReport {
    pub sample_rate: u32,
    /// Seconds written.
    pub duration: f64,
    /// The input is longer than that.
    pub truncated: bool,
}

/// Writes the input as mono, 44.1 kHz, signed 16-bit little-endian samples without a header.
pub fn write_pcm(input: &Path, output: &Path) -> Result<PcmReport> {
    let source = audio::decode_up_to(input, MAX_SECONDS + 1.0)?;
    let truncated = !source.complete || source.duration() > MAX_SECONDS;
    let (mut mono, rate) = (source.mono(), source.sample_rate);
    drop(source);
    mono.truncate((MAX_SECONDS * rate as f64) as usize);
    let samples = audio::resample(&mono, rate, RATE)?;
    let bytes: Vec<u8> = samples.iter().flat_map(|s| ((s.clamp(-1.0, 1.0) * 32767.0).round() as i16).to_le_bytes()).collect();
    std::fs::write(output, bytes).with_context(|| format!("cannot write {}", output.display()))?;
    Ok(PcmReport { sample_rate: RATE, duration: samples.len() as f64 / RATE as f64, truncated })
}
