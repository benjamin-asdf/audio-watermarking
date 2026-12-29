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
        (0..self.channels[0].len().min(samples)).map(|i| self.mono_at(i)).collect()
    }

    /// Mono sample i.
    #[inline]
    pub fn mono_at(&self, i: usize) -> f32 {
        self.channels.iter().map(|c| c[i]).sum::<f32>() / self.channels.len() as f32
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
    if from == to {
        return Ok(x.to_vec());
    }
    resample_fn(x.len(), |i| x[i], from, to)
}

/// resample of the n samples at(0..n), which need not exist as a slice (the mono mix of a track).
pub fn resample_fn(n: usize, at: impl Fn(usize) -> f32, from: u32, to: u32) -> Result<Vec<f32>> {
    use rubato::{FftFixedIn, Resampler};
    if from == to {
        return Ok((0..n).map(at).collect());
    }
    let chunk = 1024;
    let mut r = FftFixedIn::<f32>::new(from as usize, to as usize, chunk, 2, 1)?;
    let delay = r.output_delay();
    let want = (n as f64 * to as f64 / from as f64).round() as usize;
    let mut out = Vec::with_capacity(want + delay + 2 * chunk);
    // Full chunks only; the tail and the filter flush are zero-padded chunks. (process_partial
    // fails with "Insufficient buffer size 0" when it is handed an empty tail, i.e. whenever the
    // input length is a multiple of the chunk.)
    let mut pos = 0;
    let mut buf = vec![0f32; chunk];
    while out.len() < want + delay {
        let k = chunk.min(n.saturating_sub(pos));
        buf.iter_mut().zip(pos..pos + k).for_each(|(b, i)| *b = at(i));
        buf[k..].fill(0.0);
        out.extend_from_slice(&r.process(&[&buf[..]], None)?[0]);
        pos += k;
    }
    // Trimmed in place: a copy would be a second whole analysis signal.
    out.truncate(delay + want);
    out.drain(..delay);
    Ok(out)
}

fn quantise(x: f32, bits: u32) -> i32 {
    let max = ((1i64 << (bits - 1)) - 1) as f32;
    (x.clamp(-1.0, 1.0) * max).round() as i32
}

/// The samples as `write` stores them at `bits` and `decode` reads them back (q / 2^(bits-1)).
pub fn requantise(channel: &mut [f32], bits: u32) {
    let scale = (1u64 << (bits - 1)) as f64;
    for v in channel {
        *v = (quantise(*v, bits) as f64 / scale) as f32;
    }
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
        "flac" => write_flac(path, channels, sample_rate, bits)?,
        _ => bail!("output must be .wav or .flac (lossless), got {}", path.display()),
    }
    Ok(())
}

/// FLAC with the reference encoder (libFLAC 1.5, level 5, one thread per core). Against flacenc
/// on 15 minutes of a marked MP3 (24-bit), 2 cores: 1.4 s instead of 4.9 s, 163 MB instead of 290 MB;
/// a mono track 83 MB instead of 6.4 GB.
#[cfg(feature = "libflac")]
fn write_flac(path: &Path, channels: &[Vec<f32>], sample_rate: u32, bits: u32) -> Result<()> {
    use libflac_sys as f;
    struct Encoder(*mut f::FLAC__StreamEncoder);
    impl Drop for Encoder {
        fn drop(&mut self) {
            unsafe { f::FLAC__stream_encoder_delete(self.0) }
        }
    }
    let n = channels[0].len();
    let enc = Encoder(unsafe { f::FLAC__stream_encoder_new() });
    if enc.0.is_null() {
        bail!("flac: no encoder");
    }
    let name = std::ffi::CString::new(path.to_str().ok_or_else(|| anyhow!("flac: path is not UTF-8"))?)?;
    let threads = std::thread::available_parallelism().map_or(1, |t| t.get()).min(64) as u32;
    let state = |e: &Encoder| unsafe { f::FLAC__stream_encoder_get_state(e.0) };
    unsafe {
        let set = f::FLAC__stream_encoder_set_channels(enc.0, channels.len() as u32) != 0
            && f::FLAC__stream_encoder_set_bits_per_sample(enc.0, bits) != 0
            && f::FLAC__stream_encoder_set_sample_rate(enc.0, sample_rate) != 0
            && f::FLAC__stream_encoder_set_compression_level(enc.0, 5) != 0
            && f::FLAC__stream_encoder_set_total_samples_estimate(enc.0, n as u64) != 0;
        if !set {
            bail!("flac: settings refused");
        }
        // Without thread support in the build it stays at one thread, which is fine.
        f::FLAC__stream_encoder_set_num_threads(enc.0, threads);
        let init = f::FLAC__stream_encoder_init_file(enc.0, name.as_ptr(), None, std::ptr::null_mut());
        if init != f::FLAC__STREAM_ENCODER_INIT_STATUS_OK {
            bail!("flac: init status {init}");
        }
    }
    let block = 16384;
    let mut buf: Vec<i32> = Vec::with_capacity(block * channels.len());
    let mut pos = 0;
    while pos < n {
        let end = (pos + block).min(n);
        buf.clear();
        buf.extend((pos..end).flat_map(|i| channels.iter().map(move |c| quantise(c[i], bits))));
        if unsafe { f::FLAC__stream_encoder_process_interleaved(enc.0, buf.as_ptr(), (end - pos) as u32) } == 0 {
            bail!("flac: encoder state {}", state(&enc));
        }
        pos = end;
    }
    if unsafe { f::FLAC__stream_encoder_finish(enc.0) } == 0 {
        bail!("flac: finish, encoder state {}", state(&enc));
    }
    Ok(())
}

/// FLAC, encoded and written a batch of frames at a time: the same bytes as flacenc's
/// `encode_with_fixed_block_size` and `Stream::write`, without holding the stream (every encoded
/// frame stayed in memory until the end: ~1.2 GB for 15 minutes of stereo).
#[cfg(not(feature = "libflac"))]
fn write_flac(path: &Path, channels: &[Vec<f32>], sample_rate: u32, bits: u32) -> Result<()> {
    use flacenc::bitsink::ByteSink;
    use flacenc::component::{BitRepr, Stream, StreamInfo};
    use flacenc::error::Verify;
    use flacenc::source::{Context, Fill, FrameBuf};
    use std::io::{Seek, Write};
    let err = |what: &str, e: &dyn std::fmt::Debug| anyhow!("flac {what}: {e:?}");
    let config = flacenc::config::Encoder::default().into_verified().map_err(|e| err("config", &e))?;
    // Verbatim only (constant blocks still allowed): the fallback for frames flacenc codes larger
    // than the raw samples.
    let mut raw = flacenc::config::Encoder::default();
    raw.subframe_coding.use_fixed = false;
    raw.subframe_coding.use_lpc = false;
    let raw = raw.into_verified().map_err(|e| err("config", &e))?;
    let (block_size, n) = (config.block_size, channels[0].len());
    let mut info = StreamInfo::new(sample_rate as usize, channels.len(), bits as usize).map_err(|e| err("stream info", &e))?;
    info.set_block_sizes(block_size, block_size).map_err(|e| err("stream info", &e))?;
    let header = |info: &StreamInfo| -> Result<Vec<u8>> {
        let mut sink = ByteSink::new();
        Stream::with_stream_info(info.clone()).write(&mut sink).map_err(|e| err("write", &e))?;
        Ok(sink.into_inner())
    };
    let mut out = std::io::BufWriter::new(std::fs::File::create(path)?);
    // Placeholder: STREAMINFO (frame sizes, MD5) is known only at the end.
    out.write_all(&vec![0; header(&info)?.len()])?;
    let mut context = Context::new(bits as usize, channels.len());
    // Two frames per core and batch: frames are small, except where flacenc picks a pathological
    // coding (see below), and a batch is held until it is written.
    let batch = 2 * std::thread::available_parallelism().map_or(1, |n| n.get());
    let mut bufs: Vec<FrameBuf> = (0..batch).map(|_| FrameBuf::with_size(channels.len(), block_size)).collect::<Result<_, _>>().map_err(|e| err("buffer", &e))?;
    let mut interleaved = Vec::with_capacity(block_size * channels.len());
    // Frame sizes in bytes, as StreamInfo::update_frame_info keeps them.
    let (mut min_frame, mut max_frame) = (u32::MAX, 0u32);
    let (mut pos, mut first) = (0, 0);
    while pos < n {
        let mut numbers = Vec::with_capacity(batch);
        for buf in bufs.iter_mut() {
            if pos == n {
                break;
            }
            let end = (pos + block_size).min(n);
            interleaved.clear();
            interleaved.extend((pos..end).flat_map(|i| channels.iter().map(move |c| quantise(c[i], bits))));
            buf.fill_interleaved(&interleaved).map_err(|e| err("read", &e))?;
            context.fill_interleaved(&interleaved).map_err(|e| err("read", &e))?;
            numbers.push(first + numbers.len());
            pos = end;
        }
        let bufs = &bufs;
        // Each frame as bytes, in a sink of its exact size. flacenc 0.5.1 codes some 24-bit frames
        // far beyond their verbatim size (up to ~700 MB for 4096 mono samples, 6.4 GB for 15 minutes
        // of a mono MP3), so each copy counts. The frames are encoded against the STREAMINFO before
        // the first frame, like flacenc does.
        let frames = crate::earmark::dsp::par_map(&numbers, |&number| {
            let encode = |config| -> Result<Vec<u8>, String> {
                let frame = flacenc::encode_fixed_size_frame(config, &bufs[number - first], number, &info).map_err(|e| format!("encode: {e:?}"))?;
                let mut sink = ByteSink::with_capacity(frame.count_bits());
                frame.write(&mut sink).map_err(|e| format!("write: {e:?}"))?;
                Ok(sink.into_inner())
            };
            let bytes = encode(&config)?;
            // Raw samples plus generous room for frame and subframe headers.
            let verbatim = block_size * channels.len() * bits as usize / 8 + 64;
            if bytes.len() > verbatim { encode(&raw) } else { Ok(bytes) }
        });
        for bytes in frames {
            let bytes = bytes.map_err(|e| anyhow!("flac {e}"))?;
            min_frame = min_frame.min(bytes.len() as u32);
            max_frame = max_frame.max(bytes.len() as u32);
            out.write_all(&bytes)?;
        }
        first += numbers.len();
    }
    info.set_frame_sizes(min_frame as usize, max_frame as usize).map_err(|e| err("stream info", &e))?;
    info.set_md5_digest(&context.md5_digest());
    info.set_total_samples(n);
    // flacenc puts the (shorter) last frame's size into STREAMINFO's minimum block size; in a
    // fixed-blocksize stream the last block does not count; with the wrong minimum, decoders
    // (symphonia, `flac -t`) miscount sample numbers. min = max = block_size here.
    out.rewind()?;
    out.write_all(&header(&info)?)?;
    out.flush()?;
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
    /// 24-bit mono, the case flacenc 0.5.1 coded at up to 700 MB per frame: the file stays within the
    /// raw size, and decodes back to the quantised samples.
    #[test]
    fn flac_24bit_mono_stays_small_and_lossless() {
        let n = 10 * 44_100;
        // Music-like: a few tones plus low noise (LCG, deterministic).
        let mut seed = 12345u32;
        let x: Vec<f32> = (0..n)
            .map(|i| {
                seed = seed.wrapping_mul(1_664_525).wrapping_add(1_013_904_223);
                let t = i as f32 / 44_100.0;
                0.3 * (t * 220.0 * std::f32::consts::TAU).sin() + 0.2 * (t * 331.0 * std::f32::consts::TAU).sin() + 0.01 * (seed as f32 / u32::MAX as f32 - 0.5)
            })
            .collect();
        let dir = std::env::temp_dir().join(format!("wmark-flac-test-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let path = dir.join("mono24.flac");
        super::write(&path, &[x.clone()], 44_100, 24).unwrap();
        let size = std::fs::metadata(&path).unwrap().len() as usize;
        assert!(size <= n * 3 + 4096, "{size} bytes for {n} 24-bit samples");
        let back = super::decode(&path).unwrap();
        assert_eq!(back.channels.len(), 1);
        let q = |v: f32| super::quantise(v, 24);
        assert!(back.channels[0].iter().zip(&x).all(|(a, b)| super::quantise(*a, 24) == q(*b)));
        std::fs::remove_dir_all(&dir).unwrap();
    }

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
