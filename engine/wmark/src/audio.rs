//! Audio in and out without external tools: symphonia decodes (WAV, AIFF, FLAC, MP3, AAC/M4A, Ogg
//! Vorbis, ALAC), rubato resamples the analysis copy, hound and flacenc write the lossless output.

use anyhow::{anyhow, bail, Context, Result};
use std::path::Path;
use std::sync::atomic::{AtomicU64, Ordering};
use symphonia::core::audio::SampleBuffer;
use symphonia::core::codecs::{DecoderOptions, CODEC_TYPE_OPUS};
use symphonia::core::errors::Error as SymErr;
use symphonia::core::formats::FormatOptions;
use symphonia::core::io::MediaSourceStream;
use symphonia::core::meta::MetadataOptions;
use symphonia::core::probe::Hint;

pub struct Audio {
    /// One Vec per channel, samples in [-1, 1].
    pub channels: Vec<Vec<f32>>,
    pub sample_rate: u32,
    /// Bit depth of a PCM/lossless source (16 or 24), None for lossy codecs.
    pub bits: Option<u32>,
    /// False if a limit ended decoding before the end of the track.
    pub complete: bool,
}

impl Audio {
    pub fn duration(&self) -> f64 {
        self.channels[0].len() as f64 / self.sample_rate as f64
    }

    pub fn mono(&self) -> Vec<f32> {
        self.mono_start(usize::MAX)
    }

    /// The first `samples` samples as mono.
    pub fn mono_start(&self, samples: usize) -> Vec<f32> {
        let n = self.channels.len() as f32;
        (0..self.channels[0].len().min(samples)).map(|i| self.channels.iter().map(|c| c[i]).sum::<f32>() / n).collect()
    }
}

/// Longest track in minutes (f64 bits). Unlimited by default. The server sets it
/// (`WMARK_MAX_MINUTES`), because memory grows with the decoded length, which a limit on the file
/// size does not bound for compressed files.
static MAX_MINUTES: AtomicU64 = AtomicU64::new(f64::INFINITY.to_bits());

/// Limits decoding to tracks of so many minutes that also have no more samples than so many minutes
/// of 48 kHz stereo. Both count: the analysis copy has 44.1 kHz whatever the source has.
pub fn limit_minutes(minutes: f64) {
    MAX_MINUTES.store(minutes.to_bits(), Ordering::Relaxed);
}

/// Most samples (all channels) of a file that is read only in part: 10 minutes of 96 kHz stereo.
const PARTIAL_SAMPLES: f64 = 120e6;

/// Sample rates we accept. The rate comes from the file's header, and a wrong one would blow up the
/// resampled copy.
const RATES: std::ops::RangeInclusive<u32> = 8_000..=384_000;

/// The whole track; an error if it is longer than the limit.
pub fn decode(path: &Path) -> Result<Audio> {
    decode_with(path, f64::INFINITY, true)
}

/// The track, or as much of its start as the limit allows.
pub fn decode_start(path: &Path) -> Result<Audio> {
    decode_with(path, f64::INFINITY, false)
}

/// Like `decode_start`, but stops after about `max_seconds`, so a file of many hours stays cheap.
pub fn decode_up_to(path: &Path, max_seconds: f64) -> Result<Audio> {
    decode_with(path, max_seconds, false)
}

fn decode_with(path: &Path, max_seconds: f64, whole: bool) -> Result<Audio> {
    let minutes = f64::from_bits(MAX_MINUTES.load(Ordering::Relaxed));
    let max_seconds = max_seconds.min(minutes * 60.0);
    let mut max_samples = minutes * 60.0 * 48_000.0 * 2.0;
    if !whole && max_seconds.is_finite() {
        max_samples = max_samples.min(PARTIAL_SAMPLES);
    }
    let too_long = || anyhow!("this track is too long: at most {minutes:.0} minutes can be processed here, less above 48 kHz or with more than two channels");
    let file = std::fs::File::open(path).with_context(|| format!("cannot open {}", path.display()))?;
    let mss = MediaSourceStream::new(Box::new(file), Default::default());
    let mut hint = Hint::new();
    if let Some(ext) = path.extension().and_then(|e| e.to_str()) {
        hint.with_extension(ext);
    }
    let probed = symphonia::default::get_probe()
        .format(&hint, mss, &FormatOptions::default(), &MetadataOptions::default())
        .map_err(|e| anyhow!("unsupported or damaged audio file: {e}"))?;
    let mut format = probed.format;
    let codecs = symphonia::default::get_codecs();
    // The first track we can decode, so the picture track of a video file does not get in the way.
    let track = match format.tracks().iter().find(|t| codecs.get_codec(t.codec_params.codec).is_some()) {
        Some(t) => t,
        None if format.tracks().iter().any(|t| t.codec_params.codec == CODEC_TYPE_OPUS) => {
            bail!("Opus audio (.webm, .opus) cannot be read yet; use an M4A/AAC version of the file, or convert it to WAV, FLAC or MP3 first")
        }
        None => format.default_track().ok_or_else(|| anyhow!("no audio track"))?,
    };
    let track_id = track.id;
    let params = track.codec_params.clone();
    let mut decoder = codecs
        .make(&params, &DecoderOptions::default())
        .map_err(|e| anyhow!("unsupported codec: {e}"))?;
    let mut channels: Vec<Vec<f32>> = Vec::new();
    let mut sample_rate = params.sample_rate.unwrap_or(0);
    // The header counts in units of its time base, which in MP4 need not be samples.
    let announced = params.n_frames.unwrap_or(0) as f64
        * params.time_base.map_or(1.0, |t| t.numer as f64 / t.denom as f64 * sample_rate as f64);
    let announced_channels = params.channels.map_or(1, |c| c.count()) as f64;
    if whole && (announced * announced_channels > max_samples || (sample_rate > 0 && announced / sample_rate as f64 > max_seconds)) {
        return Err(too_long());
    }
    let mut complete = true;
    loop {
        let packet = match format.next_packet() {
            Ok(p) => p,
            Err(SymErr::IoError(e)) if e.kind() == std::io::ErrorKind::UnexpectedEof => break,
            Err(SymErr::ResetRequired) => break,
            Err(e) => return Err(anyhow!("cannot read audio: {e}")),
        };
        if packet.track_id() != track_id {
            continue;
        }
        let buf = match decoder.decode(&packet) {
            Ok(b) => b,
            // A damaged frame in a lossy stream: skip it, like players do.
            Err(SymErr::DecodeError(_)) => continue,
            Err(e) => return Err(anyhow!("cannot decode audio: {e}")),
        };
        let spec = *buf.spec();
        sample_rate = spec.rate;
        let ch = spec.channels.count();
        if channels.is_empty() {
            if !RATES.contains(&sample_rate) {
                bail!("unsupported sample rate: {sample_rate} Hz");
            }
            // Reserving avoids the doubling of growing vectors. The header may lie, so not more than
            // an hour is taken on trust.
            let expected = announced.min(max_seconds.min(3600.0) * sample_rate as f64).min(max_samples / ch as f64) as usize;
            channels = (0..ch).map(|_| Vec::with_capacity(expected)).collect();
        }
        let mut sb = SampleBuffer::<f32>::new(buf.capacity() as u64, spec);
        sb.copy_interleaved_ref(buf);
        for (i, s) in sb.samples().iter().enumerate() {
            channels[i % ch].push(*s);
        }
        let frames = channels[0].len() as f64;
        if frames > max_seconds * sample_rate as f64 || frames * ch as f64 > max_samples {
            if whole {
                return Err(too_long());
            }
            complete = false;
            break;
        }
    }
    if channels.is_empty() || channels[0].is_empty() || sample_rate == 0 {
        bail!("no audio in {}", path.display());
    }
    let codec_name = codecs.get_codec(params.codec).map(|d| d.short_name).unwrap_or("");
    let lossless = codec_name.starts_with("pcm") || codec_name == "flac" || codec_name == "alac";
    let bits = lossless.then(|| match params.bits_per_sample {
        Some(b) if b <= 16 => 16,
        _ => 24,
    });
    Ok(Audio { channels, sample_rate, bits, complete })
}

/// Resamples one channel (used for the 44.1 kHz analysis copy).
pub fn resample(x: &[f32], from: u32, to: u32) -> Result<Vec<f32>> {
    use rubato::{FftFixedIn, Resampler};
    if from == to {
        return Ok(x.to_vec());
    }
    let chunk = 1024;
    let mut r = FftFixedIn::<f32>::new(from as usize, to as usize, chunk, 2, 1)?;
    let delay = r.output_delay();
    let want = (x.len() as f64 * to as f64 / from as f64).round() as usize;
    let mut out = Vec::with_capacity(want + delay + 2 * chunk);
    // Full chunks only; the tail and the filter flush are zero-padded chunks. (process_partial
    // fails with "Insufficient buffer size 0" when it is handed an empty tail, i.e. whenever the
    // input length is a multiple of the chunk.)
    let mut pos = 0;
    let mut buf = vec![0f32; chunk];
    while out.len() < want + delay {
        let n = chunk.min(x.len().saturating_sub(pos));
        buf[..n].copy_from_slice(&x[pos..pos + n]);
        buf[n..].fill(0.0);
        out.extend_from_slice(&r.process(&[&buf[..]], None)?[0]);
        pos += n;
    }
    Ok(out[delay..delay + want].to_vec())
}

fn quantise(x: f32, bits: u32) -> i32 {
    let max = ((1i64 << (bits - 1)) - 1) as f32;
    (x.clamp(-1.0, 1.0) * max).round() as i32
}

/// Writes .wav or .flac (by extension) at the given bit depth (16 or 24).
pub fn write(path: &Path, channels: &[Vec<f32>], sample_rate: u32, bits: u32) -> Result<()> {
    let ext = path.extension().and_then(|e| e.to_str()).unwrap_or("").to_ascii_lowercase();
    let n = channels[0].len();
    let interleaved = || (0..n).flat_map(move |i| channels.iter().map(move |c| quantise(c[i], bits)));
    match ext.as_str() {
        "wav" => {
            let spec = hound::WavSpec {
                channels: channels.len() as u16,
                sample_rate,
                bits_per_sample: bits as u16,
                sample_format: hound::SampleFormat::Int,
            };
            let mut w = hound::WavWriter::create(path, spec)?;
            for s in interleaved() {
                w.write_sample(s)?;
            }
            w.finalize()?;
        }
        "flac" => {
            use flacenc::component::BitRepr;
            use flacenc::error::Verify;
            let samples: Vec<i32> = interleaved().collect();
            let config = flacenc::config::Encoder::default().into_verified().map_err(|e| anyhow!("flac config: {e:?}"))?;
            let source = flacenc::source::MemSource::from_samples(&samples, channels.len(), bits as usize, sample_rate as usize);
            drop(samples);
            let stream = flacenc::encode_with_fixed_block_size(&config, source, config.block_size)
                .map_err(|e| anyhow!("flac encode: {e:?}"))?;
            let mut sink = flacenc::bitsink::ByteSink::new();
            stream.write(&mut sink).map_err(|e| anyhow!("flac write: {e:?}"))?;
            drop(stream);
            let mut bytes = sink.into_inner();
            // flacenc puts the (shorter) last frame's size into STREAMINFO's minimum block size.
            // In a fixed-blocksize stream the last block does not count; with the wrong minimum,
            // decoders (symphonia, `flac -t`) miscount sample numbers. Set min = max.
            if bytes.len() > 12 && &bytes[..4] == b"fLaC" {
                let (min, max) = bytes.split_at_mut(10);
                min[8..10].copy_from_slice(&max[..2]);
            }
            std::fs::write(path, bytes)?;
        }
        _ => bail!("output must be .wav or .flac (lossless), got {}", path.display()),
    }
    Ok(())
}

/// Chromaprint fingerprint (raw, like `fpcalc -raw -length 0`), from the decoded audio.
pub fn fingerprint(a: &Audio) -> Result<Vec<i64>> {
    use rusty_chromaprint::{Configuration, Fingerprinter};
    let mut p = Fingerprinter::new(&Configuration::preset_test2());
    p.start(a.sample_rate, a.channels.len() as u32).map_err(|e| anyhow!("fingerprint: {e:?}"))?;
    let n = a.channels[0].len();
    let mut buf: Vec<i16> = Vec::with_capacity(65536);
    let mut i = 0;
    while i < n {
        buf.clear();
        for k in i..(i + 16384).min(n) {
            for c in &a.channels {
                buf.push((c[k].clamp(-1.0, 1.0) * 32767.0).round() as i16);
            }
        }
        p.consume(&buf);
        i += 16384;
    }
    p.finish();
    Ok(p.fingerprint().iter().map(|&v| v as i64).collect())
}

#[cfg(test)]
mod tests {
    /// Lengths around chunk multiples and the long 48 kHz case that used to fail.
    #[test]
    fn resample_handles_any_length() {
        for (from, n) in [(48_000u32, 8_640_000usize), (48_000, 1_440_000), (96_000, 17_280_000 / 4), (32_000, 1024 * 50), (16_000, 1024 * 50 + 1), (8_000, 1023), (48_000, 0)] {
            let x: Vec<f32> = (0..n).map(|i| (i as f32 * 0.05).sin() * 0.5).collect();
            let y = super::resample(&x, from, 44_100).unwrap_or_else(|e| panic!("{from} Hz, {n} samples: {e}"));
            assert_eq!(y.len(), (n as f64 * 44_100.0 / from as f64).round() as usize, "{from} Hz, {n} samples");
            // A 0.05 rad/sample sine keeps its amplitude away from the edges.
            if n > 10_000 {
                let peak = y[y.len() / 4..y.len() / 2].iter().fold(0f32, |m, v| m.max(v.abs()));
                assert!((peak - 0.5).abs() < 0.01, "{from} Hz, {n} samples: peak {peak}");
            }
        }
    }
}
