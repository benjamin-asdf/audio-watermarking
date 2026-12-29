# Earmark engine — design (clean-room, literature-based)

Goal: replace audiowmark (GPL-3) with our own engine under a permissive licence, at least as robust
on `engine/bench`, and closing audiowmark's gap on tempo/pitch changes.

Clean-room rule: written from the published literature below and our own ideas. audiowmark is used
only as a black-box benchmark baseline; its source is not read.

## Literature it builds on

- Bender, Gruhl, Morimoto, Lu (1996). *Techniques for data hiding.* IBM Systems Journal 35(3/4).
  Patchwork and spread-spectrum data hiding in audio.
- Cox, Kilian, Leighton, Shamoon (1997). *Secure spread spectrum watermarking for multimedia.*
  IEEE TIP 6(12).
- Kirovski, Malvar (2003). *Spread-spectrum watermarking of audio signals.* IEEE TSP 51(4).
  Log-magnitude domain chips, chip redundancy, block-level sync search, cepstral pre-filtering at the
  detector.
- Malvar, Florêncio (2003). *Improved spread spectrum: a new modulation technique for robust
  watermarking.* IEEE TSP 51(4). Host-interference cancellation (ISS).
- Seshadri, Sundberg (1994). *List Viterbi decoding algorithms with applications.* IEEE TCOM 42.
- Viterbi (1967); standard K=7 rate-1/3 convolutional codes (textbook, e.g. Lin & Costello).

Patents on the 1996–2003 techniques have expired (20-year term). Do a proper check before launch.

## Our design choices

1. **Signal model.** Analysis on a mono downmix resampled to 44.1 kHz. The watermark is a gain
   change of time-frequency tiles. The same per-sample gain is applied to every channel of the
   original at its own sample rate, so stereo image and full band are preserved.
2. **Tiles on a log-frequency grid.** 1/6-octave bands from ~700 Hz to ~6 kHz (inside what MP3,
   AAC, Opus 64k and an 8 kHz low-pass keep). A ±0.5-semitone pitch shift moves energy by about
   1/4 band, so soft decoding tolerates it even before any search. Tile time width: 4 STFT hops
   (~46 ms at hop 512).
3. **Chips.** Each tile carries ±δ dB of log-magnitude change. Coded bits are spread over several
   tiles chosen by a keyed PRNG over the whole block (interleaving), so local damage (a transient,
   a dropout) only costs a few chips per bit.
4. **ISS host-interference cancellation** (Malvar–Florêncio): subtract the host's own projection
   onto the chip pattern while embedding, so loud-but-uncorrelated music does not drown the mark.
   This is the main robustness gain over plain additive spread spectrum.
5. **Pilot instead of sync blocks.** A quarter of the tiles in each block carry a known
   pseudo-random pilot. The detector correlates the pilot against the log-spectrogram with FFTs
   along time, which finds block starts quickly. The same correlation is run over a grid of
   time-scale (tempo) and frequency-scale (pitch) factors: every pair within ±3%, and out to ±20%
   along the tempo, pitch and speed lines (Status 2026-12-07). This is our answer to tempo,
   pitch and speed changes (audiowmark: 0% on those).
6. **Coding.** 128-bit payload, tail-biting convolutional code K=7 rate 1/3, soft-decision
   **list** Viterbi. The server's 61-bit HMAC tag (see `server/src/wm/payload.clj`) turns list
   decoding into a strong check: the detector returns the L best candidates and the server keeps
   the one whose tag verifies. False-accept probability ≈ L · 2^-61.
7. **Soft combining.** When a clip holds several blocks, soft bit metrics are summed before decoding.
8. **Silence gate.** Tiles in near-silent frames are not modulated (inaudibility, and nothing to
   recover there anyway).

## Block layout (initial; tuned by benchmark)

- 16 bands × 128 tile columns = 2048 tiles ≈ 5.9 s per block, so a 10 s clip holds a full block.
- 512 pilot tiles, 1536 data tiles → 384 coded bits × 4 chips.

## Prototype → product

1. Python/numpy prototype `engine/bench/earmark_proto.py`, registered as engine `earmark` in the
   benchmark, iterated on gamelap.
2. When it matches or beats audiowmark: port to Rust inside `engine/wmark` (pure Rust: `rustfft`,
   no C++), with the prototype as the reference for test vectors. Then compile to WASM for in-browser
   detection.
3. Relicense `engine/wmark` (currently GPL-3.0-or-later because it wraps audiowmark).

## Status 2026-10-28 (prototype v2, 96-bit payload)

Benchmark (10 tracks × 30 s, `bench/report.md`): 100% exact recovery on all codec, noise, gain,
low-pass, resample attacks **and on tempo ±2% / pitch +0.5 st** (audiowmark 0%); re-record sim 90%;
10 s crop 70% (audiowmark 100%). Mean SNR 29.3 dB (audiowmark 32.3). Detect ~1 s per 30 s (numpy).

What moved the numbers, in order: fixing the silence gate (was disabling 48–75% of cells);
small independent cells instead of large tiles; multi-block chunks with coarse-to-fine tempo search;
decoding several sync hypotheses (safe because the server's HMAC tag filters candidates);
96-bit payload (+33% chips per coded bit). Tried and dropped: band down to 300 Hz (−3 dB SNR for
little gain), loudness weighting (no gain on top of 96 bits).

Open: 10 s crops (blocks are 5.9 s, so a 10 s clip has < 2 blocks of pilot), listening test,
Rust port.

## Status 2026-10-29 (Rust port, `engine/wmark`)

The prototype is ported to Rust and the CLI is self-contained (symphonia decode, rubato resampling
for the analysis copy, hound/flacenc output, rusty-chromaprint). No audiowmark, ffmpeg or fpcalc.

- Bit-exact against the prototype (`bench/xcheck_rust.py`, 10 tracks): planned cell gains within
  0.0002 dB, audio within 1e-6, identical SNR; Rust detects prototype marks and vice versa at rank 1.
- Attacks (`bench/bench_rust.py`, 10 tracks × 30 s, CLI end to end, own payloads and noise draws):
  100% on all codecs, gain, resample, low-pass, tempo ±2% and pitch +0.5 st; noise 30 dB 90%
  (hornsound, pilot z ≈ 5.4 is borderline: 3/3 fresh noise draws hit, with Rust and prototype alike);
  10 s crop 90%; re-record sim 90%. SNR mean 29.4 dB. Embed 0.5 s and detect 0.4 s per 30 s track
  (prototype: 0.2 s and 1.0 s).
- Formats (`wmark/tests/e2e.sh`): WAV 44.1/48 kHz 16/24 bit, FLAC, MP3, AAC in; WAV or FLAC out at
  the source rate and bit depth (24 bit for lossy sources).
- Fingerprints match fpcalc within 0.6% bit errors (resampler differences), so server comparisons
  with earlier fingerprints keep working.
- flacenc writes the short last frame's size as STREAMINFO's minimum block size; `audio::write`
  patches it (else symphonia and `flac -t` miscount samples).

## Status 2026-12-07 (wide tempo/pitch search, stress benchmark)

`bench/stress_rust.py` pushes the Rust CLI past the standard attack list: 143 manipulations on the
10 × 30 s corpus (`results/earmark_rust_stress.csv`) and 94 of them on 180 s excerpts of the four
weakest tracks (`results/earmark_rust_stress_long.csv`). A hit = the payload is among the candidates.

Detector changes that came out of it (`wmark/src/earmark/detect.rs`):

- **Search range.** Before: every (frequency scale, time scale) pair within ±3%, so anything beyond
  failed completely (tempo ±4%, speed ±5%, pitch ±1 st: 0/10). Now the ±3% grid plus ±20% along
  three lines: time stretch (pitch kept), pitch shift (tempo kept), speed (both move together).
  The full ±10% grid was tried: 8× the detect time and no better on those three.
- **Separate hypothesis budget** for the wide lines (2, on top of 3 from the core), so the wide
  search cannot crowd out the hypotheses of unstretched audio.
- **Coarse score summed over the blocks of a chunk** instead of taken from the first block. This is
  what makes weak tracks survive stretching, and it also lifted Opus 24/32 from 7–8/10 to 10/10.
- **Whitening per chunk**, so memory does not grow with the number of frequency scales (81 now).
- **Resampler fix** (`wmark/src/audio.rs`): files at a rate other than 44.1 kHz whose length is a
  multiple of 1024 samples failed with a rubato error in embed and detect. Covered by a unit test.

Results, 30 s clips (10 tracks) and 180 s excerpts (4 weakest tracks):

| Manipulation | 30 s clips | 180 s excerpts |
|:--|:--|:--|
| MP3 320–48 kbit/s CBR, VBR V5/V9, 64 mono | 10/10 each | 4/4 each |
| AAC 128, 64; Opus 64, 32, 24; WMA 64 | 10/10 each | 4/4 each |
| Vorbis 64 | 9/10 | 4/4 |
| Chains ending at 64 kbit/s (8 chains, 2–4 conversions) | 6 × 10/10, 2 × 9/10 | 4/4 each |
| Below 64: MP3 32 / AAC 48 / AAC 32 / Opus 16 | 4/10, 9/10, 7/10, 9/10 | 1/4, 3/4, 3/4, 4/4 |
| Sample rate 96, 48, 32, 24, 22.05, 16, 11.025 kHz; 16 and 8 bit; rate chain | 10/10 each | 4/4 each |
| Sample rate 8 kHz | 9/10 | 4/4 |
| 32 / 22.05 kHz MP3 64; 48 kHz Opus 64; 16 kHz mono Opus 64 | 10/10 each | 4/4 each |
| Speed (resampled playback) ±1% … ±20% | 10/10, two points 9/10 | 4/4 (±10, ±20) |
| Time stretch ±5/10/20%: Rubber Band R3 | 9–10/10 | 4/4 |
| Time stretch ±5/10/20%: Signalsmith Stretch | 9–10/10 | 4/4 |
| Time stretch ±5/10/20%: Rubber Band R2 | 8–10/10 | 4/4 |
| Time stretch ±5/10/20%: ffmpeg atempo | 9/10 | 4/4, +10%: 3/4 |
| Time stretch ±5/10/20%: WSOLA (audiotsm) | 8–9/10 | 4/4, −10/−20%: 3/4 |
| Time stretch ±5/10/20%: plain phase vocoder (librosa) | 7–9/10 | 3/4, −20%: 4/4 |
| Pitch shift ±0.5 … ±3 st (ffmpeg), ±1 … ±3 st (Rubber Band R3) | 8–10/10 | R3: 4/4 |
| Stretch 10% then MP3 64 / AAC 64 | 9/10 each | 4/4 each |
| Speed +6% and pitch −0.5 st together (off the three lines) | 0/10 | not run |

- 62 of the 91 misses on 30 s clips are one track (hornsound; its pilot is borderline even
  unattacked), 13 more are liveset. On 180 s every miss is hornsound.
- Detect time for 180 s of audio (30 s in brackets), search ±3% before against ±20% now:

  | Machine | before | now |
  |:--|--:|--:|
  | Intel Core i5-14600, 20 threads, Linux 7.3, rustc 1.100.1, all cores | 1.2 s (0.33 s) | 1.1 s (0.28 s) |
  | same, pinned to one core | 1.2 s | 3.7 s |
  | AMD EPYC-Rome cloud VM, 2 vCPUs, Ubuntu 24.04 | 3.0 s (0.85 s) | 4.3 s (1.06 s), 7.2 s CPU |

  Peak memory 252 MB for 180 s on the VM. Without the performance work below the wide search took
  5.8 s on one core of the i5.
- Performance work (`detect.rs`, `dsp.rs`), all checked against the stress benchmark (same hits,
  cell for cell): coarse search, fine search and whitening run on all cores (`dsp::par_map`, no
  dependency, sequential on wasm); the time-axis box filter and the fold's running mean work on
  whole rows; `fast_db` replaces `log10` in the detector (within 1e-4 dB). Tried and dropped: a
  coarse search at 1/2 or 1/4 time resolution (faster, but loses weak tracks, see `COARSE_DEC`).
- False accepts are unchanged: the candidate list is still capped at 64 and filtered by the
  server's HMAC tag.

Open:

- **Weak hosts**: addressed by the adaptive embed strength (Status 2026-12-11).
- **Combined speed and pitch changes**: searched by a second pass (Status 2026-12-20).
- **Changes beyond ±20%** are not searched (decided 2026-12-11: not needed).
- **Phase-vocoder stretching** without transient handling smears the 23 ms cells; the other five
  stretch algorithms tested do not.
- Detect time on few cores: the coarse search is 373 scale pairs × blocks, each a fold plus 47
  FFTs; fewer pairs (a smarter search order) is the remaining lever.

## Status 2026-12-11 (adaptive embed strength)

Most misses in the stress benchmark came from two tracks whose mark is weak even unattacked: pilot
z of the first 4-block chunk 6.3 (hornsound) and 7.2 (liveset) against 9.2–12.6 for the other
eight. The clean pilot z predicts who fails first, so the embedder now measures it
(`embed::plan_adaptive`, `detect::pilot_strength`):

- Plan at strength 1, apply to the analysis signal, measure the pilot z per chunk at the known
  alignment (no scale search, so it is cheap; it equals the full detector's z on these tracks).
- If the median over chunks is below 9.0, replan at 1.25, 1.5, 1.75, 2.0 and stop at the first
  strength that reaches it. Strength scales the pilot, the data amplitude and its clamp alike.
- `wmark embed` reports `strength` and `pilot_z`.

Result (`results/earmark_rust_stress_adaptive.csv`, `..._long_adaptive.csv`):

| | before | adaptive |
|:--|:--|:--|
| 30 s clips, 10 tracks × 144 cases: misses | 91 | 18 |
| of those on hornsound / liveset | 62 / 13 | 1 / 1 |
| 180 s excerpts, 4 tracks × 69 cases: misses | 8 | 0 |

- Strength chosen on 30 s clips: 1.75 (hornsound), 1.5 (liveset), 1.0 for the other eight, whose
  output is unchanged. SNR of the two: 32.2 → 28.6 dB and 24.1 → 21.4 dB. On the 180 s excerpts
  only hornsound is raised (1.25).
- The 18 remaining misses: 10 are the combined speed +6% and pitch −0.5 st case (not searched),
  4 are MP3 32 kbit/s, 1 AAC 32, 1 chain ending in Opus 32, 2 plain phase vocoder on one track.
- Embed time is unchanged within noise (0.4–1.1 s per 30 s clip, four in parallel).
- The 180 s excerpts were cut again for this run (same sources and start times); the "before"
  column is the earlier run restricted to the same 69 cases.
- Not done: a listening check of the two raised tracks at 1.5–1.75.

## Status 2026-12-20 (combined tempo and pitch changes)

Independent tempo and pitch factors (a DJ pitch fader plus a key shift, Rubber Band with both
options) lie off the three searched lines; beyond ±3% they were not found (13 of 140 cases).

- **Second pass over a grid** (`detect.rs`, `grid_pairs`): every 2nd frequency scale (step 1%) ×
  every time scale (step 0.5%) within ±20%, about 9× the pairs of the first pass. It runs only
  when the first pass finds no sync hypothesis with pilot z ≥ 6.5 in any chunk, and then on the
  first two chunks (48 s) only.
- **Result** (`results/earmark_rust_stress_grid.csv`, 10 × 30 s clips, 158 cases each): the 14
  combined cases (`combo_*` in `bench/stress_rust.py`) go from 13/140 to 137/140; the other
  1440 cases go from 18 misses to 8 (the 10 gained are the old combined case), none lost.
  The 3 combined misses are one case (tempo +8%, pitch +1 st) where the first pass finds a
  hypothesis above 6.5 near the speed line that does not decode, so the grid is skipped.
- **Cost**, 180 s track, Intel i5-14600: marked file unchanged (1.25 s on all cores, 3.8 s on one
  core). Unmarked file 1.2 → 2.3 s on all cores, 3.7 → 11.1 s on one core. Files with combined
  changes cost the same as unmarked ones. Not yet measured on the server.
- **Tried and dropped:** estimating the time scale first from the signal's own periodicity (the
  mark repeats every block, so the autocorrelation of the whitened cells should peak at the block
  lag). The music's beat dominates: marked and unmarked tracks give the same candidates. A grid
  with time-scale step 1% is half the cost but misses time scales between the steps (6/10).
- False accepts are unchanged (candidate list capped at 64, HMAC tag on the server).

## Status 2026-12-28 (MP3 previews, YouTube formats)

`wmark preview <input> <output.mp3>` writes a constant 128 kbit/s joint stereo MP3 (mono: 64 kbit/s)
and reports the duration and 800 waveform peaks. Embedder and detector are untouched.

- **Encoder: LAME** through `mp3lame-encoder` (LGPL-3.0, LAME itself LGPL-2.0, both usable in an
  AGPL-3.0-or-later program). The crate carries the C sources and compiles them with `cc`, so there
  is no system library, but a C compiler is needed. Passed over: `shine-rs` (pure Rust, but no
  psychoacoustic model), `granule-mp3` (experimental, days old), `sori-mp3-enc` (GPL-3.0-only).
- **Cargo feature `preview`**, on by default; the desktop app builds without it and stays free of C.
- 32, 44.1 and 48 kHz are kept, multiples of 11.025 kHz become 44.1 kHz, all others 48 kHz. More
  than two channels become mono. The LAME tag carries the exact length (gapless).
- **Mark in the preview** (`bench/preview.sh`): read at rank 1 in 19 of 19 marked files (10 × 30 s
  corpus, 5 mono/48/88.2/96 kHz variants, 4 full tracks of 159–416 s), and in a 15 s cut of each.
  Time per preview, decode and resampling included: 0.25–0.29 s per 30 s stereo, 1.3–3.5 s for the
  full tracks (Intel Core i5-14600, Linux 7.3, rustc 1.100.1).
- **YouTube's formats**, files made locally with ffmpeg at 128 kbit/s: AAC in M4A is read, plain and
  fragmented, also from an MP4 with a picture track (the decoder now takes the first track it can
  decode). Opus in WebM is not: symphonia has no Opus decoder, and `wmark` says so. The mark itself
  survives Opus at 48–160 kbit/s (4 tracks, decoded by ffmpeg first). A real YouTube upload is
  still untested.

## Status 2026-12-29 (embed memory)

`wmark embed` held several whole-track buffers besides the track itself (marked analysis copy,
its fine-hop power rows, interleaved i32 samples and their copy, the encoded FLAC stream). Peak memory, 15 minutes,
two cores (`taskset -c 0,1`, Intel Core i5-14600, Linux 7.3, rustc 1.100.1), output FLAC:

| Input | Before | After | Wall time |
|:--|:--|:--|:--|
| 44.1 kHz stereo MP3, 320 kbit/s | 1546 MB | 527 MB | 11.3 → 11.5 s |
| 48 kHz stereo FLAC, 16 bit | 1462 MB | 552 MB | 11.7 → 11.7 s |
| 44.1 kHz mono MP3 | 12698 MB | 2683 MB | 18.3 → 17.5 s |

Output bytes and the report (`verified`, `strength`, `pilot_z`) are unchanged on the corpus, the
three files above and three short edge cases (0.3 s; 10 s mono 48 kHz; 7 s 22.05 kHz 24 bit).

- **FLAC frame by frame** (`audio::write_flac`): flacenc's `encode_with_fixed_block_size` keeps every
  encoded frame until the end. Now frames are encoded in batches (two per core) and written right
  away; STREAMINFO (frame sizes, MD5) is patched at the end. Same bytes as before.
- **Pilot per chunk** (`detect::pilot_strength_of`, `embed::apply_range`): `plan_adaptive` no longer
  builds the whole marked analysis signal and its power rows at the fine hop; each chunk resynthesises
  only the samples its frames reach. Bit-identical (`dsp::resynth_range`, `dsp::power_rows_of`, tests).
- **Apply in place** per chunk, **no source-rate mono mix** before resampling, mono 44.1 kHz tracks
  analysed without a copy, resampler output trimmed in place.
- What is left: the track plus the 44.1 kHz mono analysis copy during planning (half the track for
  stereo). Planning straight from the track (44.1 kHz only) would save the copy.
- **Open: flacenc 0.5.1 codes 24-bit mono badly.** A 15-minute mono MP3 (written at 24 bit) gives a
  6.4 GB FLAC (WAV: 119 MB): single 4096-sample frames of hundreds of MB, where verbatim would be
  12 kB. Each such frame is held 2–3 times while it is written, hence the mono peak. 24-bit stereo is
  hit less (304 MB FLAC against 238 MB as WAV). Not fixed here, since it changes the output.

## Status 2026-12-29 (FLAC with libFLAC)

FLAC output took 43 % of an embed (4.8 of 11.3 s, 15 minutes stereo, two cores) and flacenc 0.5.1
mis-codes 24-bit frames that are coded independently (mono, or stereo without a side channel). Its bit
estimate apparently goes wrong, so LPC wins over verbatim by a wide margin while the frame is huge (cause not
confirmed). The feature `libflac` (default) writes FLAC with the reference
encoder (libFLAC 1.5.0 from libflac-sys, built with cmake, level 5, one thread per core). Without it
(the desktop build, `default-features = false`) flacenc stays, and a frame coded larger than its raw
samples is coded again verbatim. Embed, 15 minutes, `taskset -c 0,1`, same machine as above:

| Input | Before (flacenc) | libFLAC | Output size |
|:--|:--|:--|:--|
| 44.1 kHz stereo MP3, 320 kbit/s | 11.5 s, 1547 MB | 7.4 s, 525 MB | 290 → 163 MB |
| 44.1 kHz mono MP3 | 20.4 s, 14285 MB | 5.7 s, 333 MB | 6884 → 83 MB |
| 48 kHz stereo FLAC, 16 bit | 11.8 s, 1462 MB | 7.9 s, 554 MB | 95 → 96 MB |

flacenc with the verbatim fallback: 11.3 s / 188 MB, 10.6 s / 95 MB (peak still 2.6 GB: the bad frame
is built before it is replaced), 12.0 s / 95 MB. Decoded samples and the report are identical
between the two writers on the corpus, these three files and three short edge cases (16 files); every
libFLAC file passes `flac -t`. Output bytes differ from before (no users yet, so no compatibility
constraint). The server binary is built in `infra/wmark-build.Dockerfile` (bookworm plus cmake).

## Status 2026-12-29 (coarse search)

The coarse sync search (first pass and the tempo × pitch grid) was half folding, half pilot
correlation. The time-cell box that `fold` applies at the end is a circular correlation with a box,
so for the coarse search it moved into the pilot spectrum (`Correlator::with_box`, a factor conj(B)
per column); `fold_cols` only scatters and averages, in f32, with buffers reused per thread. A
column-major fold was slower (the scatter touches 47 cache lines per frame) and was dropped. The fine
search and soft bits keep `fold`. A unit test checks the z of both paths (noise with and without a
pilot, five time scales).

- Detect, 15-minute unmarked MP3, `taskset -c 0,1`: 9.7 → 7.2 s (only the first 120 s are searched).
- Stress benchmark (`results/earmark_rust_stress_speed.csv`, 10 × 30 s clips, 158 cases): the same
  1569 of 1580 hits as `earmark_rust_stress_grid.csv`, the same rank for every hit; summed detect
  time 1076 → 790 s.

## Status 2026-12-29 (embed verification)

`wmark embed` checked its output with the full `detect` (sync search over all scales) on the whole
re-decoded file, a third of the embed time. Now it decodes only the start (`MAX_DETECT_SECONDS`) and
reads it at the known alignment (`detect::detect_aligned`: scale 1, block offset from the pilot, the
same decoding as `detect`). That counts only with a sure pilot (z ≥ `SURE_Z`, the grid pass's skip
threshold); below it the full `detect` runs as before, so a weak or short mark is not reported more
readable than the search finds it (a 7 s 22.05 kHz file: aligned yes, `detect` no, report `false` as
before). Fingerprint and duration come from the written samples in memory (`audio::requantise`), so
the whole file is not decoded again.

Same `fingerprint`, `duration`, `verified`, `strength`, `pilot_z` as before on the corpus, three
15-minute files and three short edge cases (16 files). Embed, 15 minutes, `taskset -c 0,1`: stereo
MP3 6.8 → 4.2 s, mono MP3 5.0 → 2.7 s (peak 333 → 224 MB), 48 kHz stereo FLAC 7.3 → 5.0 s.

## Status 2026-12-29 (grid pass)

The grid pass (combined tempo and pitch changes) runs on every file without a sure first-pass hit,
so on every unmarked file, and was the slowest part of reading one. It now searches every 2nd time
scale (steps of 0.01, its fine search ±0.006 instead of ±0.003) and only the first chunk
(`GRID_TS_EVERY` 2, `GRID_CHUNKS` 1). Each of the four combinations of the two changes kept the 137
of 140 combined cases on the stress clips, with no case lost.

- Detect, 3-minute unmarked MP3, `taskset -c 0,1`: 6.4 → 3.5 s.
- Full stress benchmark (`results/earmark_rust_stress_grid_fast.csv`): the same 1569 of 1580 hits as
  `earmark_rust_stress_speed.csv`, the same rank for every hit; summed detect time 790 → 744 s (most
  cases have a sure first pass and never reach the grid).
