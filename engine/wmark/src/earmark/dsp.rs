//! STFT geometry like scipy.signal.stft(boundary="zeros", padded=True): frame t is centred at
//! sample t*hop. Log cell energies, and the prototype's local 2-D whitening
//! (scipy.ndimage.uniform_filter, mode "nearest").

use super::{BINS_PER_CELL, BIN_LO};
use realfft::num_complex::Complex32;
use realfft::RealFftPlanner;
use std::ops::Range;

/// Maps f over items on all cores, results in input order (so parallel and sequential runs give
/// the same output). Sequential on wasm, where threads are not available.
pub fn par_map<T: Sync, R: Send>(items: &[T], f: impl Fn(&T) -> R + Sync) -> Vec<R> {
    let threads = if cfg!(target_arch = "wasm32") { 1 } else { std::thread::available_parallelism().map_or(1, |n| n.get()) };
    let per = items.len().div_ceil(threads.max(1)).max(1);
    if threads <= 1 || items.len() <= 1 {
        return items.iter().map(f).collect();
    }
    std::thread::scope(|sc| {
        let handles: Vec<_> = items.chunks(per).map(|part| sc.spawn(|| part.iter().map(&f).collect::<Vec<R>>())).collect();
        handles.into_iter().flat_map(|h| h.join().expect("worker panicked")).collect()
    })
}

/// Periodic Hann (scipy's default for spectral analysis).
pub fn hann(n: usize) -> Vec<f32> {
    (0..n).map(|i| (0.5 - 0.5 * (2.0 * std::f64::consts::PI * i as f64 / n as f64).cos()) as f32).collect()
}

pub fn frame_count(len: usize, n_fft: usize, hop: usize) -> usize {
    let l = len + 2 * (n_fft / 2);
    let nadd = (hop - (l - n_fft) % hop) % hop;
    (l + nadd - n_fft) / hop + 1
}

/// Windowed frame t (zeros outside the signal) into buf. x holds the samples from x0 on: all of
/// the signal, or a segment that covers the frame's part of it.
fn frame(x: &[f32], x0: usize, t: usize, n_fft: usize, hop: usize, win: &[f32], buf: &mut [f32]) {
    let start = (t * hop) as isize - (n_fft / 2) as isize - x0 as isize;
    for (i, b) in buf.iter_mut().enumerate() {
        let j = start + i as isize;
        *b = if j >= 0 && (j as usize) < x.len() { x[j as usize] * win[i] } else { 0.0 };
    }
}

/// Samples that frames `frames` reach in a signal of `len` samples (the rest of each frame is
/// padding).
pub fn frame_span(frames: &Range<usize>, len: usize, n_fft: usize, hop: usize) -> Range<usize> {
    if frames.is_empty() {
        return 0..0;
    }
    let lo = (frames.start * hop).saturating_sub(n_fft / 2).min(len);
    lo..((frames.end - 1) * hop + n_fft - n_fft / 2).min(len).max(lo)
}

/// Bin-power rows for bins lo..hi (exclusive), one row per frame.
pub fn power_rows(x: &[f32], n_fft: usize, hop: usize, lo: usize, hi: usize) -> (usize, Vec<f32>) {
    let frames = frame_count(x.len(), n_fft, hop);
    (frames, power_rows_of(x, 0, 0..frames, n_fft, hop, lo, hi))
}

/// power_rows for frames `frames` only, from a segment x of the signal that starts at sample x0
/// and covers their frame_span: the same rows, bit for bit.
pub fn power_rows_of(x: &[f32], x0: usize, frames: Range<usize>, n_fft: usize, hop: usize, lo: usize, hi: usize) -> Vec<f32> {
    let win = hann(n_fft);
    let fft = RealFftPlanner::<f32>::new().plan_fft_forward(n_fft);
    let mut buf = fft.make_input_vec();
    let mut spec = fft.make_output_vec();
    let w = hi - lo;
    // scipy's stft scales by 1/sum(window). Irrelevant after whitening, except next to digital
    // silence, where the +1e-12 floor of log_cells kicks in: keep the prototype's scale there.
    let scale = 1.0 / (win.iter().map(|&v| v as f64).sum::<f64>().powi(2)) as f32;
    let mut out = vec![0f32; frames.len() * w];
    for (row, t) in out.chunks_exact_mut(w).zip(frames) {
        frame(x, x0, t, n_fft, hop, &win, &mut buf);
        fft.process(&mut buf, &mut spec).unwrap();
        for k in lo..hi {
            row[k - lo] = spec[k].norm_sqr() * scale;
        }
    }
    out
}

/// Pooling of bin power into frequency cells whose edges are scaled by freq_scale (pitch search):
/// for each cell, (bin, overlap weight) with bins taken as [k, k+1) like the embedder.
pub fn cell_pooling(n_f: usize, freq_scale: f64, n_bins: usize) -> Vec<Vec<(usize, f32)>> {
    (0..n_f)
        .map(|j| {
            let lo = (BIN_LO + BINS_PER_CELL * j) as f64 * freq_scale;
            let hi = (BIN_LO + BINS_PER_CELL * (j + 1)) as f64 * freq_scale;
            (lo.floor() as usize..=hi.ceil() as usize)
                .filter(|&k| k < n_bins)
                .filter_map(|k| {
                    let w = (hi.min(k as f64 + 1.0) - lo.max(k as f64)).max(0.0);
                    (w > 0.0).then_some((k, w as f32))
                })
                .collect()
        })
        .collect()
}

/// 10·log10 of pooled power: rows × n_f. `rows` holds bins from `bin0` on.
pub fn log_cells(rows: &[f32], frames: usize, bin0: usize, pooling: &[Vec<(usize, f32)>]) -> Vec<f32> {
    let w = rows.len() / frames.max(1);
    let n_f = pooling.len();
    let mut out = vec![0f32; frames * n_f];
    for t in 0..frames {
        let r = &rows[t * w..(t + 1) * w];
        for (j, p) in pooling.iter().enumerate() {
            let s: f32 = p.iter().map(|&(k, wt)| r[k - bin0] * wt).sum();
            out[t * n_f + j] = 10.0 * (s + 1e-12).log10();
        }
    }
    out
}

/// 10·log10(x) for x > 0, within 1e-4 dB of the exact value: exponent from the float's bits plus
/// a degree-7 polynomial for log2 of the mantissa. Branch-free, so the compiler can vectorise it;
/// the detector takes ~30 million of these per minute of audio.
#[inline]
pub fn fast_db(x: f32) -> f32 {
    const C: [f32; 8] = [3.196_978_3e-7, 1.442_652_1, -0.720_386_6, 0.472_499_52, -0.323_115_94, 0.190_420_83, -0.076_848_73, 0.014_778_721];
    let bits = x.to_bits();
    let e = ((bits >> 23) & 0xff) as i32 - 127;
    let t = f32::from_bits((bits & 0x007f_ffff) | 0x3f80_0000) - 1.0;
    let p = C[0] + t * (C[1] + t * (C[2] + t * (C[3] + t * (C[4] + t * (C[5] + t * (C[6] + t * C[7]))))));
    (e as f32 + p) * 3.010_3
}

/// log_cells with fast_db: for the detector, which needs no bit-exactness with the prototype.
pub fn log_cells_fast(rows: &[f32], frames: usize, bin0: usize, pooling: &[Vec<(usize, f32)>]) -> Vec<f32> {
    let w = rows.len() / frames.max(1);
    let n_f = pooling.len();
    let mut out = vec![0f32; frames * n_f];
    for t in 0..frames {
        let r = &rows[t * w..(t + 1) * w];
        for (j, p) in pooling.iter().enumerate() {
            let s: f32 = p.iter().map(|&(k, wt)| r[k - bin0] * wt).sum();
            out[t * n_f + j] = s + 1e-12;
        }
    }
    out.iter_mut().for_each(|v| *v = fast_db(*v));
    out
}

/// scipy uniform_filter1d, mode "nearest": window offsets -(size/2) ..= size-1-size/2.
fn box_axis(a: &[f32], rows: usize, cols: usize, size: usize, along_rows: bool) -> Vec<f32> {
    let (n, m) = if along_rows { (rows, cols) } else { (cols, rows) };
    let at = |line: usize, i: usize| if along_rows { i * cols + line } else { line * cols + i };
    let left = (size / 2) as isize;
    let right = (size - 1 - size / 2) as isize;
    let mut out = vec![0f32; a.len()];
    if along_rows {
        // Same prefix sums, kept for all columns at once: each step is one contiguous row, which
        // the compiler vectorises (per column the additions and their order are unchanged).
        let mut ext = vec![0f64; (n + size) * cols];
        for (k, e) in (-left..n as isize + right).enumerate() {
            let i = e.clamp(0, n as isize - 1) as usize;
            let (prev, next) = ext[k * cols..(k + 2) * cols].split_at_mut(cols);
            for ((nx, &pv), &v) in next.iter_mut().zip(prev.iter()).zip(&a[i * cols..(i + 1) * cols]) {
                *nx = pv + v as f64;
            }
        }
        for i in 0..n {
            let (lo, hi) = (&ext[i * cols..(i + 1) * cols], &ext[(i + size) * cols..(i + size + 1) * cols]);
            for ((o, &h), &l) in out[i * cols..(i + 1) * cols].iter_mut().zip(hi).zip(lo) {
                *o = ((h - l) / size as f64) as f32;
            }
        }
        return out;
    }
    let mut ext = vec![0f64; n + size + 1];
    for line in 0..m {
        // Prefix sums over the line extended by edge values.
        ext[0] = 0.0;
        for (k, e) in (-left..n as isize + right).enumerate() {
            let i = e.clamp(0, n as isize - 1) as usize;
            ext[k + 1] = ext[k] + a[at(line, i)] as f64;
        }
        for i in 0..n {
            out[at(line, i)] = ((ext[i + size] - ext[i]) / size as f64) as f32;
        }
    }
    out
}

pub fn box_filter(a: &[f32], rows: usize, cols: usize, size_t: usize, size_f: usize) -> Vec<f32> {
    let r = box_axis(a, rows, cols, size_t, true);
    box_axis(&r, rows, cols, size_f, false)
}

/// Local 2-D whitening (prototype `whiten`).
pub fn whiten(e: &[f32], rows: usize, cols: usize, span: usize, normalise: bool) -> Vec<f32> {
    let mean = box_filter(e, rows, cols, 5 * span, 5);
    let w: Vec<f32> = e.iter().zip(&mean).map(|(a, b)| a - b).collect();
    if !normalise {
        return w;
    }
    let abs: Vec<f32> = w.iter().map(|x| x.abs()).collect();
    let local = box_filter(&abs, rows, cols, 9 * span, 5);
    w.iter().zip(&local).map(|(x, l)| (x / (l * 1.25 + 1e-3)).clamp(-3.0, 3.0)).collect()
}

/// Weighted overlap-add synthesis helper: applies per-frame complex gains and resynthesises one
/// channel. gain(t, k) gives the linear gain for bin k of frame t.
pub fn resynth(x: &[f32], n_fft: usize, hop: usize, gain: impl FnMut(usize, usize) -> f32) -> Vec<f32> {
    resynth_range(x, n_fft, hop, 0..x.len(), gain)
}

/// Samples `range` of resynth(x, ...), bit for bit: from the frames that reach them only, which
/// are added in the same order. gain is called for those frames, in order.
pub fn resynth_range(x: &[f32], n_fft: usize, hop: usize, range: Range<usize>, mut gain: impl FnMut(usize, usize) -> f32) -> Vec<f32> {
    let range = range.start.min(x.len())..range.end.min(x.len());
    let win = hann(n_fft);
    let mut planner = RealFftPlanner::<f32>::new();
    let fwd = planner.plan_fft_forward(n_fft);
    let inv = planner.plan_fft_inverse(n_fft);
    let mut buf = fwd.make_input_vec();
    let mut spec: Vec<Complex32> = fwd.make_output_vec();
    let frames = frame_count(x.len(), n_fft, hop);
    let half = n_fft / 2;
    // Sums for the positions t * hop .. t * hop + n_fft only: once frame t is added, its first hop
    // positions are final and move to the output. (Whole-track f64 sums took 16 bytes per sample.)
    let mut acc = vec![0f64; n_fft];
    let mut norm = vec![0f64; n_fft];
    let mut out: Vec<f32> = Vec::with_capacity(range.len());
    // Padded coordinates start n_fft/2 before the signal. The first frame that reaches the range
    // starts the sums from zero, like the frame before it would have left them.
    let p0 = range.start + half;
    let first = if p0 + 1 > n_fft { (p0 + 1 - n_fft).div_ceil(hop) } else { 0 };
    let want = range.len();
    let emit = |out: &mut Vec<f32>, start: usize, acc: &[f64], norm: &[f64]| {
        for (i, (a, n)) in acc.iter().zip(norm).enumerate() {
            if start + i >= p0 && out.len() < want {
                out.push(if *n > 1e-10 { (a / n) as f32 } else { 0.0 });
            }
        }
    };
    for t in first..frames {
        if out.len() == want {
            break;
        }
        frame(x, 0, t, n_fft, hop, &win, &mut buf);
        fwd.process(&mut buf, &mut spec).unwrap();
        for (k, z) in spec.iter_mut().enumerate() {
            let g = gain(t, k);
            if g != 1.0 {
                *z *= g;
            }
        }
        // realfft needs zero imaginary parts at DC and Nyquist.
        spec[0].im = 0.0;
        spec[half].im = 0.0;
        inv.process(&mut spec, &mut buf).unwrap();
        for i in 0..n_fft {
            acc[i] += (buf[i] / n_fft as f32 * win[i]) as f64;
            norm[i] += (win[i] * win[i]) as f64;
        }
        emit(&mut out, t * hop, &acc[..hop], &norm[..hop]);
        for sums in [&mut acc, &mut norm] {
            sums.copy_within(hop.., 0);
            sums[n_fft - hop..].fill(0.0);
        }
    }
    emit(&mut out, frames * hop, &acc, &norm);
    out.resize(want, 0.0);
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn frames_like_scipy() {
        // scipy.signal.stft(np.zeros(44100), nperseg=1024, noverlap=1024-128) -> 346 frames
        assert_eq!(frame_count(44100, 1024, 128), 346);
        assert_eq!(frame_count(44100, 1024, 512), 88);
    }

    #[test]
    fn unity_gain_reconstructs() {
        let x: Vec<f32> = (0..20000).map(|i| ((i as f32) * 0.05).sin() * 0.5).collect();
        let y = resynth(&x, 1024, 512, |_, _| 1.0);
        let err = x.iter().zip(&y).map(|(a, b)| (a - b).abs()).fold(0f32, f32::max);
        assert!(err < 1e-4, "max error {err}");
    }

    /// The range versions give the whole-signal results bit for bit.
    #[test]
    fn ranges_match_whole_signal() {
        let x: Vec<f32> = (0..50_000).map(|i| (i as f32 * 0.031).sin() * 0.4 + ((i * 7919 % 1013) as f32 / 1013.0 - 0.5) * 0.1).collect();
        let gain = |t: usize, k: usize| 1.0 + 0.1 * (((t * 31 + k) % 7) as f32 - 3.0) / 3.0;
        let bits = |v: &[f32]| v.iter().map(|f| f.to_bits()).collect::<Vec<_>>();
        let whole = resynth(&x, 1024, 512, gain);
        for r in [0..0, 0..1, 0..50_000, 1..513, 511..1537, 20_000..20_001, 49_000..50_000, 49_999..50_000, 3_000..40_000] {
            assert_eq!(bits(&resynth_range(&x, 1024, 512, r.clone(), gain)), bits(&whole[r.clone()]), "resynth {r:?}");
        }
        let (frames, rows) = power_rows(&x, 1024, 128, 18, 113);
        for f in [0..1, 0..frames, 5..9, 100..300, frames - 3..frames] {
            let reach = frame_span(&f, x.len(), 1024, 128);
            let seg = power_rows_of(&x[reach.clone()], reach.start, f.clone(), 1024, 128, 18, 113);
            assert_eq!(bits(&seg), bits(&rows[f.start * 95..f.end * 95]), "rows {f:?}");
        }
    }

    #[test]
    fn box_filter_matches_scipy() {
        // scipy.ndimage.uniform_filter1d(np.arange(6.), 4, mode="nearest")
        //   -> [0.25, 0.75, 1.5, 2.5, 3.5, 4.25]
        let a: Vec<f32> = (0..6).map(|i| i as f32).collect();
        let r = box_axis(&a, 6, 1, 4, true);
        let want = [0.25, 0.75, 1.5, 2.5, 3.5, 4.25];
        assert!(r.iter().zip(want).all(|(a, b)| (a - b).abs() < 1e-6), "{r:?}");
    }

    #[test]
    fn fast_db_is_within_1e_4_db() {
        let mut worst = 0f32;
        let mut x = 1e-12f32;
        while x < 1e9 {
            worst = worst.max((super::fast_db(x) - 10.0 * x.log10()).abs());
            x *= 1.000_37;
        }
        assert!(worst < 1e-4, "worst error {worst} dB");
    }
}
