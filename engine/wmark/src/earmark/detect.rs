//! Detection (prototype `detect_list`): band log-energies at a fine hop → local 2-D whitening →
//! fold modulo the block period → pilot circular cross-correlation over a grid of frequency scales
//! (pitch) and time scales (tempo; ±3% jointly, ±20% along the tempo, pitch and speed lines), coarse then fine → soft bits weighted by pilot strength, summed
//! across chunks → list Viterbi = ranked candidates.

use super::{code, dsp, layout, BINS_PER_CELL, BIN_LO, BLOCK, CODED_BITS, FINE_HOP, N_FFT, TU};
use realfft::num_complex::Complex32;
use realfft::RealFftPlanner;
use std::collections::HashSet;
use std::sync::Arc;

const P: usize = BLOCK / FINE_HOP; // fold bins per block (2048)
const FPT: usize = TU / FINE_HOP; // fold bins per time cell (8)
/// Time resolution divisor of the coarse search (fold bins per block = P / COARSE_DEC). Kept at
/// full resolution: 2 and 4 are faster (1 core, 180 s of audio: 3.7 s and 3.1 s against 4.9 s) but
/// lose weak tracks (112 and 104 hits against 114 on 126 weak-track cases).
const COARSE_DEC: usize = 1;
const MIN_SEGMENT: f64 = 0.6;
const CHUNK_BLOCKS: usize = 4;
const COARSE_KEEP: usize = 3;
const FINE_STEP: f64 = 0.0005;
/// Sync hypotheses below this pilot z are ignored; wrong ones only add candidates, which the
/// server's HMAC tag rejects.
const Z_MIN: f32 = 4.0;
const PER_DECODE: usize = 8;
pub const LIST_SIZE: usize = 64;

const SCALE_STEP: f64 = 0.005;
/// Inside ±CORE every (frequency scale, time scale) pair is searched, as in the prototype.
const CORE: f64 = 0.03;
/// Outside the core, up to ±RANGE, only three lines are searched: tempo (time stretch, fs = 1),
/// pitch shift (ts = 1) and speed (resampled playback, fs = ts). The full grid at this range costs
/// ~8× the time and finds nothing more on those three.
const RANGE: f64 = 0.20;
/// Sync hypotheses kept from outside the core, on top of COARSE_KEEP from inside: a separate
/// budget, so the wide search cannot crowd out the hypotheses of unstretched audio.
const WIDE_KEEP: usize = 2;
/// Frames of context on each side of a chunk for the whitening filters (9 time cells).
const MARGIN: usize = 9 * FPT;

/// Combined tempo and pitch changes off the three lines: a second coarse pass over the grid of
/// every 2nd frequency scale × every 2nd time scale within ±RANGE (41 × 41 pairs, about 4× the first
/// pass). It only runs when the first pass finds no sync hypothesis at GRID_SKIP_Z or above in any
/// chunk, and then on the first GRID_CHUNKS chunks only: unmodified files and files on the lines
/// cost what they did before, unmarked files and combined changes pay for the grid.
const GRID_FS_EVERY: usize = 2;
const GRID_SKIP_Z: f32 = 6.5;
/// A pilot this strong is a sure hit for `detect` too (it then skips the grid pass).
pub const SURE_Z: f32 = GRID_SKIP_Z;
/// Sync hypotheses kept from the grid pass.
const GRID_KEEP: usize = 2;
const GRID_CHUNKS: usize = 1;
/// The grid pass searches every 2nd time scale (steps of 0.01) and refines over ±0.006. With
/// GRID_CHUNKS 1 a third of the former cost (3-minute unmarked MP3 on two cores: 6.4 → 3.5 s), the
/// same 137 of 140 combined cases in the stress benchmark.
const GRID_TS_EVERY: usize = 2;

fn core(v: f64) -> bool {
    (v - 1.0).abs() <= CORE + 1e-9
}

/// 1 - RANGE ..= 1 + RANGE in steps of 0.005 (the core is the prototype's 13 values).
fn scales() -> Vec<f64> {
    let n = (RANGE / SCALE_STEP).round() as i64;
    (-n..=n).map(|i| ((1.0 + SCALE_STEP * i as f64) * 1e4).round() / 1e4).collect()
}

fn on_first_pass(fs: f64, ts: f64) -> bool {
    (core(fs) && core(ts)) || fs == 1.0 || ts == 1.0 || fs == ts
}

/// Coarse (frequency scale index, time scale) pairs of the grid pass (those not in the first pass).
fn grid_pairs(sc: &[f64]) -> Vec<(usize, f64)> {
    let mut pairs = Vec::new();
    for (si, &fs) in sc.iter().enumerate().step_by(GRID_FS_EVERY) {
        pairs.extend(sc.iter().enumerate().filter(|(i, &ts)| i % GRID_TS_EVERY == 0 && !on_first_pass(fs, ts)).map(|(_, &ts)| (si, ts)));
    }
    pairs
}

/// Coarse (frequency scale index, time scale, in core) triples.
fn coarse_pairs(sc: &[f64]) -> Vec<(usize, f64, bool)> {
    let mut pairs = Vec::new();
    for (si, &fs) in sc.iter().enumerate() {
        for &ts in sc {
            let in_core = core(fs) && core(ts);
            if on_first_pass(fs, ts) {
                pairs.push((si, ts, in_core));
            }
        }
    }
    pairs
}

struct Correlator {
    /// Fold bins per block.
    p: usize,
    fwd: Arc<dyn realfft::RealToComplex<f32>>,
    inv: Arc<dyn realfft::ComplexToReal<f32>>,
    /// conj(rfft) of each pilot column.
    h: Vec<Vec<Complex32>>,
}

/// Reused per thread by the coarse search: fold sums and counts, FFT buffers.
struct Scratch {
    cols: Vec<f32>,
    count: Vec<u32>,
    col: Vec<f32>,
    spec: Vec<Complex32>,
    acc: Vec<Complex32>,
    fft: Vec<Complex32>,
    sc: Vec<f32>,
}

thread_local! {
    static SCRATCH: std::cell::RefCell<Option<Scratch>> = const { std::cell::RefCell::new(None) };
}

impl Correlator {
    /// p fold bins per block (P, or P / COARSE_DEC for the coarse search).
    fn new(n_f: usize, p: usize) -> Correlator {
        let mut planner = RealFftPlanner::<f32>::new();
        let fwd = planner.plan_fft_forward(p);
        let inv = planner.plan_fft_inverse(p);
        let mut cols = vec![vec![0f32; p]; n_f];
        for c in &layout::get().pilot {
            cols[c.f][c.t * (p / layout::get().n_t)] += c.s;
        }
        let h = cols
            .into_iter()
            .map(|mut col| {
                let mut s = fwd.make_output_vec();
                fwd.process(&mut col, &mut s).unwrap();
                s.iter().map(|z| z.conj()).collect()
            })
            .collect();
        Correlator { p, fwd, inv, h }
    }

    /// For folds without the time-cell box (`fold_cols`): the circular mean over p / n_t bins that
    /// `fold` applies is a correlation with a box b, so in the spectrum it is a factor conj(B) on
    /// every column, taken into the pilot here once.
    fn with_box(mut self) -> Correlator {
        let p = self.p;
        let cell = p / layout::get().n_t;
        let mut b = vec![0f32; p];
        b[..cell].iter_mut().for_each(|v| *v = 1.0 / cell as f32);
        let mut bs = self.fwd.make_output_vec();
        self.fwd.process(&mut b, &mut bs).unwrap();
        for h in &mut self.h {
            for (z, b) in h.iter_mut().zip(&bs) {
                *z *= b.conj();
            }
        }
        self
    }

    /// pilot_z of a fold from `fold_cols` (p bins × n_f), with buffers reused per thread.
    fn pilot_z_cols(&self, cols: &[f32], n_f: usize, sc: &mut Scratch) -> f32 {
        let p = self.p;
        sc.acc.iter_mut().for_each(|a| *a = Complex32::new(0.0, 0.0));
        for f in 0..n_f {
            for (i, c) in sc.col.iter_mut().enumerate() {
                *c = cols[i * n_f + f];
            }
            self.fwd.process_with_scratch(&mut sc.col, &mut sc.spec, &mut sc.fft).unwrap();
            for (a, (x, h)) in sc.acc.iter_mut().zip(sc.spec.iter().zip(&self.h[f])) {
                *a += x * h;
            }
        }
        sc.acc[0].im = 0.0;
        sc.acc[p / 2].im = 0.0;
        self.inv.process_with_scratch(&mut sc.acc, &mut sc.sc, &mut sc.fft).unwrap();
        let mean = sc.sc.iter().map(|&v| v as f64).sum::<f64>() / p as f64;
        let var = sc.sc.iter().map(|&v| (v as f64 - mean).powi(2)).sum::<f64>() / p as f64;
        let best = sc.sc.iter().copied().fold(f32::NEG_INFINITY, f32::max);
        ((best as f64 - mean) / (var.sqrt() + 1e-9)) as f32
    }

    /// Runs f with this thread's scratch, sized for p bins and n_f columns.
    fn with_scratch<R>(&self, n_f: usize, f: impl FnOnce(&mut Scratch) -> R) -> R {
        let p = self.p;
        SCRATCH.with(|cell| {
            let mut slot = cell.borrow_mut();
            if slot.as_ref().is_none_or(|s| s.col.len() != p || s.cols.len() != p * n_f) {
                let fft_len = self.fwd.get_scratch_len().max(self.inv.get_scratch_len());
                *slot = Some(Scratch {
                    cols: vec![0.0; p * n_f],
                    count: vec![0; p],
                    col: vec![0.0; p],
                    spec: self.fwd.make_output_vec(),
                    acc: self.fwd.make_output_vec(),
                    fft: vec![Complex32::new(0.0, 0.0); fft_len],
                    sc: vec![0.0; p],
                });
            }
            f(slot.as_mut().unwrap())
        })
    }

    /// Pilot z-score and block offset of a folded segment g (p × n_f).
    fn pilot_z(&self, g: &[f32], n_f: usize) -> (f32, usize) {
        let p = self.p;
        let mut acc = vec![Complex32::new(0.0, 0.0); p / 2 + 1];
        let mut col = vec![0f32; p];
        let mut s = self.fwd.make_output_vec();
        let mut scratch = self.fwd.make_scratch_vec();
        for f in 0..n_f {
            for i in 0..p {
                col[i] = g[i * n_f + f];
            }
            self.fwd.process_with_scratch(&mut col, &mut s, &mut scratch).unwrap();
            for (a, (x, h)) in acc.iter_mut().zip(s.iter().zip(&self.h[f])) {
                *a += x * h;
            }
        }
        acc[0].im = 0.0;
        acc[p / 2].im = 0.0;
        let mut sc = vec![0f32; p];
        self.inv.process(&mut acc, &mut sc).unwrap();
        let mean = sc.iter().map(|&v| v as f64).sum::<f64>() / p as f64;
        let var = sc.iter().map(|&v| (v as f64 - mean).powi(2)).sum::<f64>() / p as f64;
        let std = var.sqrt() + 1e-9;
        let (o, best) = sc.iter().enumerate().fold((0, f32::NEG_INFINITY), |(bo, bv), (i, &v)| if v > bv { (i, v) } else { (bo, bv) });
        (((best as f64 - mean) / std) as f32, o)
    }
}

/// `fold` without the final time-cell box (p bins × n_f, like `fold`) into sc.cols: the
/// coarse search's correlator has the box in its pilot (`Correlator::with_box`).
fn fold_cols(w: &[f32], base: usize, rows: std::ops::Range<usize>, n_f: usize, time_scale: f64, p: usize, sc: &mut Scratch) {
    let bin_len = (BLOCK / p) as f64;
    sc.cols.iter_mut().for_each(|v| *v = 0.0);
    sc.count.iter_mut().for_each(|v| *v = 0);
    for t in rows {
        let pos = (t * FINE_HOP) as f64 * time_scale;
        let bin = ((pos % BLOCK as f64) / bin_len).floor() as usize % p;
        sc.count[bin] += 1;
        for (acc, &v) in sc.cols[bin * n_f..(bin + 1) * n_f].iter_mut().zip(&w[(t - base) * n_f..(t - base + 1) * n_f]) {
            *acc += v;
        }
    }
    for (row, &n) in sc.cols.chunks_exact_mut(n_f).zip(&sc.count) {
        if n > 1 {
            row.iter_mut().for_each(|v| *v /= n as f32);
        }
    }
}

/// Fold whitened frames (absolute frame indices `rows`; w holds frames from `base` on) into p
/// block-phase bins, then average over each time cell (circular box of p / n_t bins).
fn fold(w: &[f32], base: usize, rows: std::ops::Range<usize>, n_f: usize, time_scale: f64, p: usize) -> Vec<f32> {
    let bin_len = (BLOCK / p) as f64;
    let cell = p / layout::get().n_t;
    let mut s = vec![0f64; p * n_f];
    let mut c = vec![0u32; p];
    for t in rows {
        let pos = (t * FINE_HOP) as f64 * time_scale;
        let bin = ((pos % BLOCK as f64) / bin_len).floor() as usize % p;
        c[bin] += 1;
        let row = &w[(t - base) * n_f..(t - base + 1) * n_f];
        for (acc, &v) in s[bin * n_f..(bin + 1) * n_f].iter_mut().zip(row) {
            *acc += v as f64;
        }
    }
    let mut f_avg = s;
    for (row, &n) in f_avg.chunks_exact_mut(n_f).zip(&c) {
        if n > 0 {
            row.iter_mut().for_each(|v| *v /= n as f64);
        }
    }
    // Circular running mean over `cell` bins, all frequency cells of a bin at once (per cell the
    // sums are taken in the same order as a column-wise loop would).
    let mut g = vec![0f32; p * n_f];
    let mut run = vec![0f64; n_f];
    for k in 0..cell {
        for (r, &v) in run.iter_mut().zip(&f_avg[k * n_f..(k + 1) * n_f]) {
            *r += v;
        }
    }
    for i in 0..p {
        let (add, sub) = (&f_avg[((i + cell) % p) * n_f..][..n_f], &f_avg[i * n_f..(i + 1) * n_f]);
        for (((o, r), &a), &b) in g[i * n_f..(i + 1) * n_f].iter_mut().zip(run.iter_mut()).zip(add).zip(sub) {
            *o = (*r / cell as f64) as f32;
            *r += a - b;
        }
    }
    g
}

fn soft_bits(g: &[f32], o: usize, n_f: usize) -> Vec<f32> {
    let y: Vec<f32> = layout::get()
        .data
        .iter()
        .map(|chips| chips.iter().map(|c| g[((o + c.t * FPT) % P) * n_f + c.f] * c.s).sum())
        .collect();
    normalise(&y)
}

fn normalise(y: &[f32]) -> Vec<f32> {
    let mean = y.iter().map(|&v| v as f64).sum::<f64>() / y.len() as f64;
    let std = (y.iter().map(|&v| (v as f64 - mean).powi(2)).sum::<f64>() / y.len() as f64).sqrt() + 1e-9;
    y.iter().map(|&v| (v as f64 / std) as f32).collect()
}

struct Hyp {
    z: f32,
    scale: usize,
    o: usize,
    g: Vec<f32>,
}

/// Sync hypotheses of one chunk, best first: from the first pass (core grid and lines), or with
/// `grid` from the grid pass.
#[allow(clippy::too_many_arguments)]
fn sync_chunk(corr: &Correlator, coarse_corr: &Correlator, w_by_fs: &[Vec<f32>], base: usize, start: usize, stop: usize, n_f: usize, grid: bool) -> Vec<Hyp> {
    // Coarse score of a scale pair: pilot z summed over the chunk's blocks, each folded on its own
    // (a coarse time-scale error drifts by more than a cell over several blocks, so they cannot be
    // folded together; summing the z-scores still pulls a weak pilot out of the noise).
    let blocks: Vec<std::ops::Range<usize>> = (start..stop)
        .step_by(P)
        .map(|b| b..stop.min(b + P))
        .filter(|r| r.start == start || r.len() as f64 >= MIN_SEGMENT * P as f64)
        .collect();
    let coarse_z = |si: usize, ts: f64| -> f32 {
        coarse_corr.with_scratch(n_f, |sc| {
            blocks
                .iter()
                .map(|r| {
                    fold_cols(&w_by_fs[si], base, r.clone(), n_f, ts, P / COARSE_DEC, sc);
                    let cols = std::mem::take(&mut sc.cols);
                    let z = coarse_corr.pilot_z_cols(&cols, n_f, sc);
                    sc.cols = cols;
                    z
                })
                .sum()
        })
    };
    // Fine steps on each side of a coarse time scale: half the coarse step (±0.003), on the grid
    // pass's coarser time step accordingly wider.
    let half = if grid { 6 * GRID_TS_EVERY } else { 6 };
    let fine = |kept: &[(usize, f64)]| -> Vec<Hyp> {
        dsp::par_map(kept, |&(si, ts0)| {
            let mut best: Option<Hyp> = None;
            for k in 0..=2 * half {
                let ts = ts0 - half as f64 * FINE_STEP + k as f64 * FINE_STEP;
                let g = fold(&w_by_fs[si], base, start..stop, n_f, ts, P);
                let (z, o) = corr.pilot_z(&g, n_f);
                if best.as_ref().is_none_or(|b| z > b.z) {
                    best = Some(Hyp { z, scale: si, o, g });
                }
            }
            best.unwrap()
        })
    };
    let sc = scales();
    let kept: Vec<(usize, f64)> = if grid {
        let mut coarse: Vec<(f32, usize, f64)> = dsp::par_map(&grid_pairs(&sc), |&(si, ts)| (coarse_z(si, ts), si, ts));
        coarse.sort_by(|a, b| b.0.total_cmp(&a.0));
        coarse.iter().take(GRID_KEEP).map(|c| (c.1, c.2)).collect()
    } else {
        let mut coarse: Vec<(f32, usize, f64, bool)> = dsp::par_map(&coarse_pairs(&sc), |&(si, ts, in_core)| (coarse_z(si, ts), si, ts, in_core));
        coarse.sort_by(|a, b| b.0.total_cmp(&a.0));
        coarse.iter().filter(|c| c.3).take(COARSE_KEEP).chain(coarse.iter().filter(|c| !c.3).take(WIDE_KEEP)).map(|c| (c.1, c.2)).collect()
    };
    let mut hyps = fine(&kept);
    hyps.sort_by(|a, b| b.z.total_cmp(&a.z));
    hyps
}

/// Pilot z of each full chunk (CHUNK_BLOCKS blocks; of the whole signal when it is shorter) at the
/// known alignment: no scale search, block start at sample 0. Used at embed time on the freshly
/// marked analysis signal to tell how much margin the mark has on this track.
pub fn pilot_strength(mono: &[f32]) -> Vec<f32> {
    pilot_strength_of(mono.len(), |r| mono[r].to_vec())
}

/// pilot_strength of a signal of `len` samples that is given piecewise: samples(range) returns
/// those samples. Each chunk asks for its own range (with MARGIN), so the signal need not exist
/// as a whole; the result is the same, bit for bit.
pub fn pilot_strength_of(len: usize, samples: impl Fn(std::ops::Range<usize>) -> Vec<f32> + Sync) -> Vec<f32> {
    let n_f = layout::get().n_f;
    let hi = BIN_LO + BINS_PER_CELL * n_f + 1;
    let frames = dsp::frame_count(len, N_FFT, FINE_HOP);
    if frames == 0 {
        return Vec::new();
    }
    let pool = dsp::cell_pooling(n_f, 1.0, hi);
    let corr = Correlator::new(n_f, P);
    let span = CHUNK_BLOCKS * P;
    let mut starts: Vec<usize> = (0..frames).step_by(span).filter(|&s| s + span <= frames).collect();
    if starts.is_empty() {
        starts.push(0);
    }
    dsp::par_map(&starts, |&s| {
        let stop = frames.min(s + span);
        let (base, end) = (s.saturating_sub(MARGIN), frames.min(stop + MARGIN));
        let reach = dsp::frame_span(&(base..end), len, N_FFT, FINE_HOP);
        let x = samples(reach.clone());
        let rows = dsp::power_rows_of(&x, reach.start, base..end, N_FFT, FINE_HOP, BIN_LO, hi);
        let e = dsp::log_cells_fast(&rows, end - base, BIN_LO, &pool);
        let w = dsp::whiten(&e, end - base, n_f, FPT, true);
        corr.pilot_z(&fold(&w, base, s..stop, n_f, 1.0, P), n_f).0
    })
}

/// Candidates at the known alignment (the embedder's: no scale search, block start where the
/// signal starts; the block offset still comes from the pilot): what `wmark embed` checks on the file
/// it wrote, in a fraction of the time `detect` takes. Per chunk the pilot-weighted soft bits, decoded
/// combined and per chunk like in `detect`. Also returns the best chunk's pilot z: below
/// SURE_Z the result says less than `detect` would (a weak or short mark the search may miss).
pub fn detect_aligned(mono: &[f32]) -> (Vec<Vec<u8>>, f32) {
    let n_f = layout::get().n_f;
    let hi = BIN_LO + BINS_PER_CELL * n_f + 1;
    let len = mono.len();
    let frames = dsp::frame_count(len, N_FFT, FINE_HOP);
    if frames == 0 {
        return (Vec::new(), 0.0);
    }
    let pool = dsp::cell_pooling(n_f, 1.0, hi);
    let corr = Correlator::new(n_f, P);
    let span = CHUNK_BLOCKS * P;
    let mut starts: Vec<usize> = (0..frames).step_by(span).filter(|&s| ((frames.min(s + span) - s) as f64) >= MIN_SEGMENT * P as f64).collect();
    if starts.is_empty() {
        starts.push(0);
    }
    let chunks: Vec<(f32, Vec<f32>)> = dsp::par_map(&starts, |&s| {
        let stop = frames.min(s + span);
        let (base, end) = (s.saturating_sub(MARGIN), frames.min(stop + MARGIN));
        let reach = dsp::frame_span(&(base..end), len, N_FFT, FINE_HOP);
        let rows = dsp::power_rows_of(&mono[reach.clone()], reach.start, base..end, N_FFT, FINE_HOP, BIN_LO, hi);
        let e = dsp::log_cells_fast(&rows, end - base, BIN_LO, &pool);
        let w = dsp::whiten(&e, end - base, n_f, FPT, true);
        let g = fold(&w, base, s..stop, n_f, 1.0, P);
        let (z, o) = corr.pilot_z(&g, n_f);
        (z, soft_bits(&g, o, n_f))
    });
    let mut total = vec![0f32; CODED_BITS];
    let mut decoded: Vec<(f32, Vec<u8>, f32)> = Vec::new();
    for (z, sb) in chunks.iter().filter(|(z, _)| *z >= Z_MIN) {
        for (t, v) in total.iter_mut().zip(sb) {
            *t += z * v;
        }
        decoded.extend(code::list_viterbi(&normalise(sb)).into_iter().take(PER_DECODE).map(|(m, b)| (m, b, *z)));
    }
    if total.iter().any(|&v| v != 0.0) {
        decoded.extend(code::list_viterbi(&normalise(&total)).into_iter().take(PER_DECODE).map(|(m, b)| (m, b, f32::INFINITY)));
    }
    decoded.sort_by(|a, b| b.0.total_cmp(&a.0).then(b.2.total_cmp(&a.2)));
    let mut seen = HashSet::new();
    let best = chunks.iter().map(|c| c.0).fold(0.0, f32::max);
    (decoded.into_iter().filter(|(_, b, _)| seen.insert(b.clone())).map(|(_, b, _)| b).take(LIST_SIZE).collect(), best)
}

pub struct Detection {
    /// Candidate payloads (bits), best first.
    pub candidates: Vec<Vec<u8>>,
    /// Per chunk: (pilot z, frequency scale) of each accepted sync hypothesis.
    pub segments: Vec<Vec<(f32, f64)>>,
}

/// mono: 44.1 kHz analysis signal.
pub fn detect(mono: &[f32]) -> Detection {
    let l = layout::get();
    let n_f = l.n_f;
    let fs_list = scales();
    // Bins needed by the widest frequency scale.
    let lo = ((BIN_LO as f64) * fs_list[0]).floor() as usize;
    let hi = (((BIN_LO + BINS_PER_CELL * n_f) as f64) * fs_list[fs_list.len() - 1]).ceil() as usize + 1;
    let (frames, rows) = dsp::power_rows(mono, N_FFT, FINE_HOP, lo, hi.min(N_FFT / 2 + 1));
    let n_bins = rows.len() / frames.max(1);
    let poolings: Vec<_> = fs_list.iter().map(|&fs| dsp::cell_pooling(n_f, fs, hi.min(N_FFT / 2 + 1))).collect();
    let corr = Correlator::new(n_f, P);
    let coarse_corr = Correlator::new(n_f, P / COARSE_DEC).with_box();
    let span = CHUNK_BLOCKS * P;
    let mut starts: Vec<usize> = (0..frames)
        .step_by(span)
        .filter(|&s| ((frames.min(s + span) - s) as f64) >= MIN_SEGMENT * P as f64)
        .collect();
    if starts.is_empty() {
        starts.push(0);
    }
    let mut total = vec![0f32; CODED_BITS];
    // (metric, bits, z) with z = inf for the combined decode, which wins ties.
    let mut decoded: Vec<(f32, Vec<u8>, f32)> = Vec::new();
    let mut segments = Vec::new();
    // Whitened cells of a chunk per frequency scale, with MARGIN frames of context: memory stays
    // per chunk, whatever the track length.
    let sync = |s: usize, grid: bool| -> Vec<Hyp> {
        let stop = frames.min(s + span);
        let (base, end) = (s.saturating_sub(MARGIN), frames.min(stop + MARGIN));
        let w_by_fs: Vec<Vec<f32>> = dsp::par_map(&poolings, |pool| {
            let e = dsp::log_cells_fast(&rows[base * n_bins..end * n_bins], end - base, lo, pool);
            dsp::whiten(&e, end - base, n_f, FPT, true)
        });
        sync_chunk(&corr, &coarse_corr, &w_by_fs, base, s, stop, n_f, grid)
    };
    let mut by_chunk: Vec<Vec<Hyp>> = starts.iter().map(|&s| sync(s, false)).collect();
    if by_chunk.iter().flatten().all(|h| h.z < GRID_SKIP_Z) {
        for (hyps, &s) in by_chunk.iter_mut().zip(&starts).take(GRID_CHUNKS) {
            hyps.extend(sync(s, true));
            hyps.sort_by(|a, b| b.z.total_cmp(&a.z));
        }
    }
    for hyps in by_chunk {
        let hyps: Vec<Hyp> = hyps.into_iter().filter(|h| h.z >= Z_MIN).collect();
        segments.push(hyps.iter().map(|h| (h.z, fs_list[h.scale])).collect());
        for (i, h) in hyps.iter().enumerate() {
            let sb = soft_bits(&h.g, h.o, n_f);
            if i == 0 {
                for (t, v) in total.iter_mut().zip(&sb) {
                    *t += h.z * v;
                }
            }
            decoded.extend(code::list_viterbi(&normalise(&sb)).into_iter().take(PER_DECODE).map(|(m, b)| (m, b, h.z)));
        }
    }
    if total.iter().any(|&v| v != 0.0) {
        decoded.extend(code::list_viterbi(&normalise(&total)).into_iter().take(PER_DECODE).map(|(m, b)| (m, b, f32::INFINITY)));
    }
    decoded.sort_by(|a, b| b.0.total_cmp(&a.0).then(b.2.total_cmp(&a.2)));
    let mut seen = HashSet::new();
    let candidates = decoded.into_iter().filter(|(_, b, _)| seen.insert(b.clone())).map(|(_, b, _)| b).take(LIST_SIZE).collect();
    Detection { candidates, segments }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The coarse path (fold without the box, box in the pilot spectrum) gives the z of the
    /// original path (fold with the box, plain pilot), on noise with an embedded pilot and on pure
    /// noise, across time scales that leave bins empty or doubled.
    #[test]
    fn boxed_coarse_path_matches_fold_and_pilot_z() {
        let n_f = layout::get().n_f;
        let (base, rows) = (5, 5..5 + P);
        let mut seed = 7u32;
        let mut noise = || {
            seed = seed.wrapping_mul(1_664_525).wrapping_add(1_013_904_223);
            seed as f32 / u32::MAX as f32 - 0.5
        };
        let mut w: Vec<f32> = (0..(P + 20) * n_f).map(|_| noise()).collect();
        let marked = w.clone();
        let mut with_pilot = marked;
        for c in &layout::get().pilot {
            for k in 0..FPT {
                let t = base + c.t * FPT + k;
                with_pilot[(t - base) * n_f + c.f] += 0.3 * c.s;
            }
        }
        let plain = Correlator::new(n_f, P);
        let boxed = Correlator::new(n_f, P).with_box();
        for w in [&mut w, &mut with_pilot] {
            for ts in [1.0, 0.97, 1.0123, 0.8, 1.2] {
                let want = plain.pilot_z(&fold(w, base, rows.clone(), n_f, ts, P), n_f).0;
                let got = boxed.with_scratch(n_f, |sc| {
                    fold_cols(w, base, rows.clone(), n_f, ts, P, sc);
                    let cols = std::mem::take(&mut sc.cols);
                    let z = boxed.pilot_z_cols(&cols, n_f, sc);
                    sc.cols = cols;
                    z
                });
                assert!((want - got).abs() < 1e-3 * want.abs().max(1.0), "ts {ts}: {want} vs {got}");
            }
        }
    }
}
