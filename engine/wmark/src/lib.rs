//! Embed and detect Earmark watermarks, self-contained (no external tools).
//!
//! The engine (`earmark`) is our own, ported from the Python prototype; `audio` decodes, resamples,
//! writes and fingerprints. The detector returns a ranked candidate list; telling a real payload
//! from noise is the server's job: real payloads carry an HMAC tag (see server `wm.payload`).

// flacenc writes FLAC only without the libflac feature (the desktop build).
#[cfg(feature = "libflac")]
use flacenc as _;
pub mod audio;
pub mod earmark;
pub mod pcm;
#[cfg(feature = "preview")]
pub mod preview;

use anyhow::{bail, Result};
use serde::Serialize;
use sha2::{Digest, Sha256};
use std::borrow::Cow;
use std::path::{Path, PathBuf};

/// Detection looks at most at this much audio (memory stays bounded for whole albums; the mark
/// repeats every 6 s anyway).
pub const MAX_DETECT_SECONDS: f64 = 120.0;

#[derive(Debug, Serialize)]
pub struct EmbedReport {
    pub output: PathBuf,
    pub payload: String,
    /// The output was re-read and the payload found again.
    pub verified: bool,
    /// Embed strength chosen for this track (1.0 = standard, up to 2.0 for tracks that hold the mark badly).
    pub strength: f32,
    /// Pilot z of the mark at that strength (median over chunks of 4 blocks).
    pub pilot_z: f32,
    pub sha256: String,
    pub fingerprint: Vec<i64>,
    pub duration: f64,
}

#[derive(Debug, Serialize, PartialEq)]
pub struct Candidate {
    pub payload: String,
    /// 1 = best.
    pub rank: usize,
}

#[derive(Debug, Serialize)]
pub struct DetectReport {
    pub candidates: Vec<Candidate>,
    pub fingerprint: Vec<i64>,
    pub duration: f64,
}

pub fn valid_payload(p: &str) -> bool {
    p.len() == earmark::PAYLOAD_BITS / 4 && p.chars().all(|c| c.is_ascii_hexdigit())
}

fn sha256_file(path: &Path) -> Result<String> {
    let mut hasher = Sha256::new();
    std::io::copy(&mut std::fs::File::open(path)?, &mut hasher)?;
    Ok(hasher.finalize().iter().map(|b| format!("{b:02x}")).collect())
}

/// The 44.1 kHz mono analysis copy; of a mono 44.1 kHz track, the track itself (the mix of one
/// channel is that channel). Other tracks are mixed down while they are resampled, so the mix
/// at the source rate is not held as well.
fn analysis_copy(a: &audio::Audio, max_seconds: Option<f64>) -> Result<Cow<'_, [f32]>> {
    let samples = a.channels[0].len().min(max_seconds.map_or(usize::MAX, |s| (s * a.sample_rate as f64) as usize));
    let at_sr = a.sample_rate == earmark::SR as u32;
    Ok(match a.channels.len() {
        1 if at_sr => Cow::Borrowed(&a.channels[0][..samples]),
        _ if at_sr => Cow::Owned(a.mono_start(samples)),
        _ => Cow::Owned(audio::resample_fn(samples, |i| a.mono_at(i), a.sample_rate, earmark::SR as u32)?),
    })
}

fn candidates(a: &audio::Audio) -> Result<Vec<Candidate>> {
    let d = earmark::detect::detect(&analysis_copy(a, Some(MAX_DETECT_SECONDS))?);
    Ok(d.candidates.iter().enumerate().map(|(i, b)| Candidate { payload: earmark::hex_from_bits(b), rank: i + 1 }).collect())
}

/// Marks `input` (any supported format) into `output` (.wav or .flac, lossless) with the 96-bit
/// payload (24 hex digits). Keeps the sample rate, channels and (for lossless sources) bit depth.
pub fn embed(input: &Path, output: &Path, payload: &str) -> Result<EmbedReport> {
    if !valid_payload(payload) {
        bail!("payload must be {} hex digits", earmark::PAYLOAD_BITS / 4);
    }
    let payload = payload.to_ascii_lowercase();
    // Whole tracks are held in memory, so each copy is replaced or dropped as soon as it is done.
    let mut track = audio::decode(input)?;
    let (plan, strength, pilot_z) = earmark::embed::plan_adaptive(&analysis_copy(&track, None)?, &earmark::bits_from_hex(&payload).unwrap());
    for channel in &mut track.channels {
        earmark::embed::apply_in_place(&plan, channel, track.sample_rate);
    }
    drop(plan);
    audio::write(output, &track.channels, track.sample_rate, track.bits.unwrap_or(24))?;
    drop(track);

    let check = audio::decode(output)?;
    let verified = candidates(&check)?.iter().any(|c| c.payload == payload);
    Ok(EmbedReport {
        output: output.to_path_buf(),
        payload,
        verified,
        strength,
        pilot_z,
        sha256: sha256_file(output)?,
        fingerprint: audio::fingerprint(&check)?,
        duration: check.duration(),
    })
}

/// Reads the mark. Of a track beyond the length limit only the start is read (and fingerprinted).
pub fn detect(input: &Path) -> Result<DetectReport> {
    let a = audio::decode_start(input)?;
    Ok(DetectReport { candidates: candidates(&a)?, fingerprint: audio::fingerprint(&a)?, duration: a.duration() })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn payload_validation() {
        assert!(valid_payload("0123456789abcdef01234567"));
        assert!(!valid_payload("0123"));
        assert!(!valid_payload("0123456789abcdef0123456g"));
    }

    #[test]
    fn hex_roundtrip() {
        let h = "0123456789abcdef01234567";
        assert_eq!(earmark::hex_from_bits(&earmark::bits_from_hex(h).unwrap()), h);
    }
}
