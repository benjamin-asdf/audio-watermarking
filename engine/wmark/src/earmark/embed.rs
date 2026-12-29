//! Embedding (prototype `embed`): cell gains are planned on the 44.1 kHz mono analysis copy, then
//! applied to every channel of the original at its own sample rate.

use super::{code, detect, dsp, layout, ALPHA, ALPHA_MAX, BINS_PER_CELL, BIN_LO, HOP, ISS_LAMBDA, N_FFT, SILENCE_REL_DB, SR, TU};

/// Planned gains in dB: n_tc time cells × n_f frequency cells.
pub struct Plan {
    pub n_tc: usize,
    pub n_f: usize,
    pub delta: Vec<f32>,
}

/// mono: 44.1 kHz analysis signal. payload: PAYLOAD_BITS bits. strength: 1.0 = the standard ±ALPHA dB
/// (pilot, data amplitude and its clamp all scale with it).
pub fn plan(mono: &[f32], payload: &[u8], strength: f32) -> Plan {
    let (alpha, alpha_max) = (ALPHA * strength, ALPHA_MAX * strength);
    let l = layout::get();
    let n_f = l.n_f;
    let n = mono.len();
    let target: Vec<f32> = code::encode(payload).iter().map(|&c| 2.0 * c as f32 - 1.0).collect();

    // Host cell values in dB, 2 synthesis-hop frames per time cell.
    let bin_hi = BIN_LO + BINS_PER_CELL * n_f;
    let (frames, rows) = dsp::power_rows(mono, N_FFT, HOP, BIN_LO, bin_hi);
    let pooling = dsp::cell_pooling(n_f, 1.0, N_FFT / 2 + 1);
    let e = dsp::log_cells(&rows, frames, BIN_LO, &pooling);
    drop(rows);
    let fpt = TU / HOP;
    let n_tc = n.div_ceil(TU);
    let e_cell: Vec<f32> = (0..n_tc)
        .flat_map(|tc| {
            let e = &e;
            (0..n_f).map(move |f| {
                // Rows past the end repeat the last frame (np.pad mode="edge").
                (0..fpt).map(|k| e[(tc * fpt + k).min(frames - 1) * n_f + f]).sum::<f32>() / fpt as f32
            })
        })
        .collect();
    drop(e);
    let host = dsp::whiten(&e_cell, n_tc, n_f, 1, false);

    let mut delta = vec![0f32; n_tc * n_f];
    let n_t = l.n_t;
    for k in 0..n_tc.div_ceil(n_t) {
        let base = k * n_t;
        for c in &l.pilot {
            if base + c.t < n_tc {
                delta[(base + c.t) * n_f + c.f] = alpha * c.s;
            }
        }
        for (bit, chips) in l.data.iter().enumerate() {
            let (mut sum, mut count) = (0f32, 0usize);
            for c in chips {
                if base + c.t < n_tc {
                    sum += host[(base + c.t) * n_f + c.f] * c.s;
                    count += 1;
                }
            }
            let proj = sum / count.max(1) as f32;
            let amp = (alpha * target[bit] - ISS_LAMBDA * proj).clamp(-alpha_max, alpha_max);
            for c in chips {
                if base + c.t < n_tc {
                    delta[(base + c.t) * n_f + c.f] = c.s * amp;
                }
            }
        }
    }
    // Silence gate: leave cells far below the loudest cell alone.
    let loudest = e_cell.iter().copied().fold(f32::NEG_INFINITY, f32::max);
    for (d, &e) in delta.iter_mut().zip(&e_cell) {
        if e < loudest - SILENCE_REL_DB {
            *d = 0.0;
        }
    }
    Plan { n_tc, n_f, delta }
}

/// Strengths tried in order by `plan_adaptive`.
pub const STRENGTHS: [f32; 5] = [1.0, 1.25, 1.5, 1.75, 2.0];
/// Pilot z (per chunk of 4 blocks, clean marked signal) that `plan_adaptive` asks for. Typical
/// tracks reach 9–13 at strength 1; the tracks that lose the mark first under codecs and time
/// stretching sit at 6–7.
pub const PILOT_Z_TARGET: f32 = 9.0;

/// The plan at the lowest strength whose mark reads back with enough margin: the plan is applied
/// to the analysis signal and the pilot is measured at the known alignment (median over chunks).
/// Tracks that hold the mark well stay at strength 1; weak hosts get up to 2. Signals shorter than
/// a chunk have a proportionally lower target. Returns (plan, strength, pilot z).
pub fn plan_adaptive(mono: &[f32], payload: &[u8]) -> (Plan, f32, f32) {
    let target = PILOT_Z_TARGET * (mono.len() as f32 / (4 * super::BLOCK) as f32).sqrt().min(1.0);
    let mut last = None;
    for strength in STRENGTHS {
        let p = plan(mono, payload, strength);
        // Per chunk of the marked signal, so it is never held whole.
        let mut z = detect::pilot_strength_of(mono.len(), |r| apply_range(&p, mono, SR as u32, r));
        z.sort_by(f32::total_cmp);
        let z = z.get(z.len() / 2).copied().unwrap_or(0.0);
        last = Some((p, strength, z));
        if z >= target {
            break;
        }
    }
    last.unwrap()
}

/// Applies the plan to one channel sampled at `sr`. At 44.1 kHz this is the prototype exactly
/// (N_FFT 1024, bins 18..112 in pairs); other rates use a window of the same duration and map each
/// bin to a cell by frequency, and each frame to a time cell by time.
pub fn apply(plan: &Plan, channel: &[f32], sr: u32) -> Vec<f32> {
    apply_range(plan, channel, sr, 0..channel.len())
}

/// Samples per chunk of apply_in_place; far more than a frame (8916 samples at 384 kHz).
const APPLY_CHUNK: usize = 1 << 20;

/// apply, in place: chunk by chunk, each written back once the next chunk, whose first frames read
/// the end of it, is done. The same samples as apply, without a second copy of the channel.
pub fn apply_in_place(plan: &Plan, channel: &mut [f32], sr: u32) {
    let mut done: Option<(usize, Vec<f32>)> = None;
    let mut start = 0;
    while start < channel.len() {
        let end = (start + APPLY_CHUNK).min(channel.len());
        let out = apply_range(plan, channel, sr, start..end);
        if let Some((at, prev)) = done.replace((start, out)) {
            channel[at..at + prev.len()].copy_from_slice(&prev);
        }
        start = end;
    }
    if let Some((at, prev)) = done {
        channel[at..at + prev.len()].copy_from_slice(&prev);
    }
}

/// Samples `range` of apply(plan, channel, sr), bit for bit.
pub fn apply_range(plan: &Plan, channel: &[f32], sr: u32, range: std::ops::Range<usize>) -> Vec<f32> {
    let n_fft = if sr as usize == SR { N_FFT } else { ((N_FFT as f64 * sr as f64 / SR as f64) / 2.0).round() as usize * 2 };
    let hop = n_fft / 2;
    let bin_hz = sr as f64 / n_fft as f64;
    let cell_bin_hz = SR as f64 / N_FFT as f64;
    // Cell of each bin, or none.
    let bin_cell: Vec<Option<usize>> = (0..=n_fft / 2)
        .map(|k| {
            let b44 = if sr as usize == SR { k as f64 } else { k as f64 * bin_hz / cell_bin_hz };
            if b44 < BIN_LO as f64 {
                return None;
            }
            let j = ((b44 - BIN_LO as f64) / BINS_PER_CELL as f64).floor() as usize;
            (j < plan.n_f).then_some(j)
        })
        .collect();
    let mut gains: Vec<f32> = Vec::new();
    let mut last_tc = usize::MAX;
    dsp::resynth_range(channel, n_fft, hop, range, |t, k| {
        let tc = ((t * hop) as f64 * SR as f64 / sr as f64 / TU as f64).floor() as usize;
        let tc = tc.min(plan.n_tc - 1);
        if tc != last_tc {
            gains = plan.delta[tc * plan.n_f..(tc + 1) * plan.n_f].iter().map(|d| 10f32.powf(d / 20.0)).collect();
            last_tc = tc;
        }
        match bin_cell[k] {
            Some(j) => gains[j],
            None => 1.0,
        }
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    /// plan_adaptive measures the pilot per chunk of the marked signal; the result is the one of
    /// the whole marked signal.
    #[test]
    fn chunked_pilot_strength_matches_whole() {
        let n = 2 * 4 * super::super::BLOCK + 300_000;
        let mono: Vec<f32> = (0..n).map(|i| (i as f32 * 0.021).sin() * 0.3 + (((i * 7919) % 1009) as f32 / 1009.0 - 0.5) * 0.2).collect();
        let p = plan(&mono, &[1, 0, 1, 1].repeat(super::super::PAYLOAD_BITS / 4), 1.0);
        let whole = detect::pilot_strength(&apply(&p, &mono, SR as u32));
        let chunked = detect::pilot_strength_of(n, |r| apply_range(&p, &mono, SR as u32, r));
        assert_eq!(whole.len(), 2);
        assert_eq!(whole.iter().map(|z| z.to_bits()).collect::<Vec<_>>(), chunked.iter().map(|z| z.to_bits()).collect::<Vec<_>>());
    }

    #[test]
    fn apply_in_place_matches_apply() {
        let n = 2 * APPLY_CHUNK + 12_345;
        let x: Vec<f32> = (0..n).map(|i| (i as f32 * 0.017).sin() * 0.3 + (((i * 7919) % 1009) as f32 / 1009.0 - 0.5) * 0.2).collect();
        let p = plan(&x, &[0, 1, 1, 0].repeat(super::super::PAYLOAD_BITS / 4), 1.0);
        for sr in [SR as u32, 48_000] {
            let mut y = x.clone();
            apply_in_place(&p, &mut y, sr);
            assert!(y.iter().zip(apply(&p, &x, sr)).all(|(a, b)| a.to_bits() == b.to_bits()), "{sr} Hz");
        }
    }
}
