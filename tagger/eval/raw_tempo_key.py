"""Raw tempo and key estimates, before any decision -> work/raw_<set>.json (synth, beatless, jamendo).
usage: raw_tempo_key.py <spike dir> [processes]"""
import json
import subprocess
import sys
import time
from concurrent.futures import ProcessPoolExecutor
from pathlib import Path
import essentia
import essentia.standard as es
import numpy as np
sys.path[:0] = [str(Path(__file__).parent), str(Path(__file__).parent.parent)]
import synth

essentia.log.infoActive = essentia.log.warningActive = False
WORK = Path(__file__).parent.parent / "work"
PROFILES = ("edma", "bgate", "temperley", "krumhansl", "shaath")


def raw(x):
    out, n = {}, 120 * 44100
    start = max(0, (len(x) - n) // 2)
    middle = x[start:start + n].copy()
    t = time.perf_counter()
    bpm, ticks, confidence, _, _ = es.RhythmExtractor2013(method="multifeature")(middle)
    out["bpm"], out["confidence"], out["ticks"] = float(bpm), float(confidence), [round(float(v), 4) for v in ticks]
    out["t_multi"] = time.perf_counter() - t; t = time.perf_counter()
    out["degara"] = float(es.RhythmExtractor2013(method="degara")(middle)[0])
    out["t_degara"] = time.perf_counter() - t; t = time.perf_counter()
    for p in PROFILES:
        key, scale, strength = es.KeyExtractor(profileType=p)(x)
        out[p] = [f"{key} {scale}", float(strength)]
    out["t_key"] = (time.perf_counter() - t) / len(PROFILES)
    return out


def synthetic(job):
    rhythm, bpm, root, minor, seed = job
    return {"rhythm": rhythm, "true": bpm, "key": f"{synth.NOTES[root]} {'minor' if minor else 'major'}",
            **raw(synth.track(rhythm, bpm, root, minor, seed=seed))}


def beatless(job):
    return {"rhythm": job[0], **raw(synth.beatless(job[0], seed=job[1]))}


def jamendo(path):
    data = subprocess.run(["ffmpeg", "-v", "error", "-t", "600", "-i", str(path), "-ac", "1", "-ar", "44100", "-f", "f32le", "-"],
                          capture_output=True, check=True).stdout
    return {"id": path.stem, **raw(np.frombuffer(data, np.float32))}


def main():
    opus = Path(sys.argv[1]) / "data/jamendo/opus"
    tempi = range(60, 181, 5)
    # Fractional tempi too: a producer may work at 93.4.
    jobs = {"synth": (synthetic, [(r, b + 0.37 * (i % 3), (i * 5 + b // 5) % 12, (i + b // 5) % 2 == 0, 31 * i + b)
                                  for i, r in enumerate(synth.RHYTHMS) for b in tempi]),
            "beatless": (beatless, [(k, s) for k in ("pad", "rubato piano", "wind", "drone") for s in range(10)]),
            "jamendo": (jamendo, sorted(opus.glob("*.opus"), key=lambda p: int(p.stem)))}
    with ProcessPoolExecutor(int(sys.argv[2]) if len(sys.argv) > 2 else 6) as pool:
        for name, (f, args) in jobs.items():
            (WORK / f"raw_{name}.json").write_text(json.dumps(list(pool.map(f, args))))
            print(name, len(args), flush=True)


main()
