"""Stress the Rust CLI beyond the standard attack list: where does detection stop?
Three axes: lossy bitrate (MP3/AAC/Opus down to speech rates, transcode chains), tempo (time
stretch, pitch kept), speed (resampled playback: tempo and pitch move together), plus pitch alone.
Same hit rule as bench_rust.py (payload among the candidates).
Run from engine/bench: python stress_rust.py corpus/*.wav  -> results/earmark_rust_stress.csv + table.
Options: --only a,b (attack name prefixes; "none" always runs), --tag x (results/earmark_rust_stress_x.csv)."""
import argparse, csv, subprocess, sys, tempfile
from concurrent.futures import ProcessPoolExecutor
from pathlib import Path

import numpy as np
import soundfile as sf

import attacks
from attacks import chain, codec, filt, pitch

mp3 = lambda k: codec(["-c:a", "libmp3lame", "-b:a", f"{k}k"], "mp3")
aac = lambda k: codec(["-c:a", "aac", "-b:a", f"{k}k"], "m4a")
opus = lambda k: codec(["-c:a", "libopus", "-b:a", f"{k}k"], "opus")
tempo = lambda pct: filt(f"atempo={1 + pct / 100:.4f}")


def speed(pct):
    """Play faster/slower by resampling: duration and pitch both change by pct."""
    return lambda x, sr: filt(f"asetrate={int(sr * (1 + pct / 100))},aresample={sr}")(x, sr)


STRESS = {"none": lambda x, sr: (x, sr)}
STRESS |= {f"mp3_{k}": mp3(k) for k in (320, 192, 128, 96, 64, 48, 32)}
STRESS |= {"mp3_vbr_v5": codec(["-c:a", "libmp3lame", "-q:a", "5"], "mp3"),
           "mp3_vbr_v9": codec(["-c:a", "libmp3lame", "-q:a", "9"], "mp3"),
           "mp3_64_mono": codec(["-c:a", "libmp3lame", "-b:a", "64k", "-ac", "1"], "mp3")}
STRESS |= {f"aac_{k}": aac(k) for k in (128, 64, 48, 32)}
STRESS |= {f"opus_{k}": opus(k) for k in (64, 32, 24, 16)}
STRESS |= {"mp3_320>128>64": chain(mp3(320), mp3(128), mp3(64)),
           "mp3_128>aac_64>opus_32": chain(mp3(128), aac(64), opus(32))}
STRESS |= {f"tempo_{p:+d}pct": tempo(p) for p in (1, -1, 2, -2, 3, -3, 4, -4, 5, -5, 8, -8, 10, -10, 12, -12, 15, -15, 20, -20)}
STRESS |= {f"speed_{p:+d}pct": speed(p) for p in (1, -1, 2, -2, 3, -3, 4, -4, 5, -5, 8, -8, 10, -10, 12, -12, 15, -15, 20, -20)}
STRESS |= {f"pitch_{s:+.1f}st": pitch(s) for s in (0.5, -0.5, 1.0, -1.0, 1.5, -1.5, 2.0, -2.0, 3.0, -3.0)}
STRESS |= {"tempo_+2pct>mp3_128": chain(tempo(2), mp3(128)),
           "speed_+2pct>mp3_128": chain(speed(2), mp3(128)),
           "tempo_+8pct>mp3_128": chain(tempo(8), mp3(128)),
           "speed_-8pct>aac_64": chain(speed(-8), aac(64)),
           "speed_+6pct>pitch_-0.5st": chain(speed(6), pitch(-0.5))}


## --- Acceptance groups: conversions down to 64 kbit/s, sample rates, time-stretch algorithms ---

vorbis = lambda k: codec(["-c:a", "libvorbis", "-b:a", f"{k}k"], "ogg")
wma = lambda k: codec(["-c:a", "wmav2", "-b:a", f"{k}k"], "wma")

STRESS |= {"to64_vorbis_64": vorbis(64), "to64_wma_64": wma(64),
           "to64_mp3_128>mp3_64": chain(mp3(128), mp3(64)),
           "to64_aac_128>aac_64": chain(aac(128), aac(64)),
           "to64_opus_128>opus_64": chain(opus(128), opus(64)),
           "to64_mp3_64x3": chain(mp3(64), mp3(64), mp3(64)),
           "to64_mp3_64>aac_64>opus_64": chain(mp3(64), aac(64), opus(64)),
           "to64_aac_256>mp3_128>vorbis_96>opus_64": chain(aac(256), mp3(128), vorbis(96), opus(64)),
           "to64_mp3_192>aac_96>mp3_64": chain(mp3(192), aac(96), mp3(64))}


def to_rate(sr2, enc=("-c:a", "pcm_f32le"), ext="wav"):
    """Deliver the file at another sample rate (the detector gets it at that rate)."""
    def attack(x, sr):
        with tempfile.TemporaryDirectory() as d:
            src, mid, dst = f"{d}/in.wav", f"{d}/mid.{ext}", f"{d}/out.wav"
            sf.write(src, x, sr, subtype="FLOAT")
            subprocess.run(["ffmpeg", "-nostdin", "-v", "error", "-y", "-i", src, "-ar", str(sr2), *enc, mid], check=True)
            subprocess.run(["ffmpeg", "-nostdin", "-v", "error", "-y", "-i", mid, "-c:a", "pcm_f32le", dst], check=True)
            y, sr_out = sf.read(dst, dtype="float32", always_2d=True)
        return y, sr_out
    return attack


STRESS |= {f"sr_{r}": to_rate(r) for r in (96000, 48000, 32000, 24000, 22050, 16000, 11025, 8000)}
STRESS |= {"sr_48000>44100>32000": chain(to_rate(48000), to_rate(44100), to_rate(32000)),
           "sr_44100_16bit": to_rate(44100, ("-c:a", "pcm_s16le")),
           "sr_44100_8bit": to_rate(44100, ("-c:a", "pcm_u8")),
           "sr_32000_mp3_64": to_rate(32000, ("-c:a", "libmp3lame", "-b:a", "64k"), "mp3"),
           "sr_22050_mp3_64": to_rate(22050, ("-c:a", "libmp3lame", "-b:a", "64k"), "mp3"),
           "sr_48000_opus_64": to_rate(48000, ("-c:a", "libopus", "-b:a", "64k"), "opus"),
           "sr_16000_opus_64_mono": to_rate(16000, ("-c:a", "libopus", "-b:a", "64k", "-ac", "1"), "opus")}


def rubberband(engine, pct=0, semitones=0.0):
    """Rubber Band 4 CLI: engine "-2" (R2, phase vocoder with transient handling) or "-3" (R3)."""
    def attack(x, sr):
        with tempfile.TemporaryDirectory() as d:
            sf.write(f"{d}/in.wav", x, sr, subtype="FLOAT")
            subprocess.run(["rubberband", "-q", engine, "-T", f"{1 + pct / 100:.4f}", "-p", f"{semitones}",
                            f"{d}/in.wav", f"{d}/out.wav"], check=True, capture_output=True)
            y, _ = sf.read(f"{d}/out.wav", dtype="float32", always_2d=True)
        return y, sr
    return attack


def signalsmith(pct):
    """Signalsmith Stretch (python-stretch), default preset."""
    def attack(x, sr):
        import python_stretch as ps
        want = x.shape[0] / (1 + pct / 100)
        for factor in (1 + pct / 100, 1 / (1 + pct / 100)):   ## the binding's factor direction is checked by length
            st = ps.Signalsmith.Stretch()
            st.preset(x.shape[1], sr)
            st.setTimeFactor(factor)
            y = np.asarray(st.process(np.ascontiguousarray(x.T))).T.astype("float32")
            if abs(y.shape[0] / want - 1) < 0.02:
                return y, sr
        raise RuntimeError("signalsmith: output length does not match the tempo")
    return attack


def phase_vocoder(pct):
    """Plain phase vocoder (librosa.effects.time_stretch)."""
    def attack(x, sr):
        import librosa
        return librosa.effects.time_stretch(x.T, rate=1 + pct / 100).T.astype("float32"), sr
    return attack


def wsola(pct):
    """WSOLA (audiotsm)."""
    def attack(x, sr):
        from audiotsm import wsola as tsm
        from audiotsm.io.array import ArrayReader, ArrayWriter
        w = ArrayWriter(x.shape[1])
        tsm(x.shape[1], speed=1 + pct / 100).run(ArrayReader(np.ascontiguousarray(x.T)), w)
        return w.data.T.astype("float32"), sr
    return attack


ALGOS = {"atempo": tempo, "rubberband_r2": lambda p: rubberband("-2", p), "rubberband_r3": lambda p: rubberband("-3", p),
         "signalsmith": signalsmith, "phase_vocoder": phase_vocoder, "wsola": wsola}
STRESS |= {f"ts_{name}_{p:+d}pct": make(p) for name, make in ALGOS.items() for p in (-20, -10, -5, 5, 10, 20)}
STRESS |= {f"ps_rubberband_r3_{st:+d}st": rubberband("-3", 0, st) for st in (-3, -2, -1, 1, 2, 3)}
STRESS |= {"ts_rubberband_r3_+10pct>mp3_64": chain(rubberband("-3", 10), mp3(64)),
           "ts_signalsmith_-10pct>aac_64": chain(signalsmith(-10), aac(64))}

## Combined changes off the tempo, pitch and speed lines: independent tempo and pitch factors.
STRESS |= {f"combo_speed{sp:+d}pct_pitch{st:+.1f}st": chain(speed(sp), pitch(st))
           for sp, st in ((6, -0.5), (-6, 1.0), (10, -1.0), (-10, 0.5), (4, 2.0), (15, -2.0))}
STRESS |= {f"combo_rb3_tempo{p:+d}pct_pitch{st:+d}st": rubberband("-3", p, st)
           for p, st in ((8, 1), (-8, -1), (12, -2), (-15, 2), (5, 3), (20, 1))}
STRESS |= {"combo_tempo+10pct_speed-5pct": chain(tempo(10), speed(-5)),
           "combo_speed+8pct_pitch+1.0st>mp3_128": chain(speed(8), pitch(1.0), mp3(128))}


def main(argv):
    ap = argparse.ArgumentParser()
    ap.add_argument("paths", nargs="+")
    ap.add_argument("--only", default="")
    ap.add_argument("--tag", default="")
    a = ap.parse_args(argv)
    paths = a.paths
    global STRESS
    if a.only:
        STRESS = {k: v for k, v in STRESS.items() if k == "none" or k.startswith(tuple(a.only.split(",")))}
    attacks.ATTACKS = STRESS          ## bench_rust.run_track iterates attacks.ATTACKS
    import bench_rust
    with ProcessPoolExecutor(max_workers=4) as ex:
        rows = [r for rs in ex.map(bench_rust.run_track, enumerate(paths)) for r in rs]
    out = Path(__file__).parent / "results" / ("earmark_rust_stress%s.csv" % (a.tag and "_" + a.tag))
    with open(out, "w", newline="") as f:
        w = csv.DictWriter(f, fieldnames=list(rows[0]))
        w.writeheader()
        w.writerows(rows)
    print(f"| attack | hit | rank 1 | missed tracks |\n|:--|--:|--:|:--|")
    for name in STRESS:
        rs = [r for r in rows if r["attack"] == name]
        missed = ", ".join(r["track"].removesuffix(".wav") for r in rs if not r["hit"])
        print(f"| {name} | {sum(r['hit'] for r in rs)}/{len(rs)} | {sum(r['rank'] == 1 for r in rs)}/{len(rs)} | {missed} |")
    print(f"\nerrors: {sum(1 for r in rows if r['error'])}; rows: {len(rows)}; "
          f"mean detect {sum(r['detect_s'] for r in rows) / len(rows):.2f} s (4 in parallel) -> {out}")


if __name__ == "__main__":
    main(sys.argv[1:])
