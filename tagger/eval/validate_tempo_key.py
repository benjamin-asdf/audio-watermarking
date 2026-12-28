"""Validates tempo_key.py on synthesised tracks and on real ones whose producers or titles name the
tempo or key. usage: validate_tempo_key.py <spike dir> [processes]"""
import ast
import csv
import subprocess
import sys
from collections import Counter
from concurrent.futures import ProcessPoolExecutor
from pathlib import Path
import numpy as np
sys.path[:0] = [str(Path(__file__).parent), str(Path(__file__).parent.parent)]
import synth
from tempo_key import tempo_and_key

# Jamendo track id -> tempo from the BPM tag or the title. 1086615 says 390.
REAL_BPM = {1056338: 140, 1176257: 91, 1133319: 108, 1079320: 140, 1119115: 140, 1119128: 140, 1044302: 140, 1044307: 185,
            1044308: 140, 1084291: 120, 1109353: 121, 1086586: 80, 1086615: 390, 1086616: 150, 1321736: 127, 1397366: 88,
            352748: 126, 520641: 142, 1413170: 140}
# Jamendo track id -> key from the title in MTG-Jamendo's raw.meta.tsv.
REAL_KEY = {146584: "F major", 196259: "G major", 271565: "F minor", 285271: "D minor", 285908: "D minor", 359659: "C# minor",
            389855: "A minor", 464018: "A major", 470745: "B major", 470746: "B minor", 470758: "Eb minor", 470793: "F# major",
            753082: "C major", 944141: "C minor", 944144: "Eb major", 1057724: "F major", 1169708: "F# major", 1370478: "E minor"}
GENRES = {"house/techno/trance": {"house", "deephouse", "techno", "trance"}, "classical": {"classical"}, "ambient": {"ambient"}}


def tempo_verdict(found, true, tolerance=0.01):
    if found is None:
        return "null"
    near = lambda f: abs(found / (true * f) - 1) <= tolerance
    return "exact" if near(1) else "half/double" if near(2) or near(0.5) else "wrong"


def key_verdict(found, true):
    if found is None:
        return "null"
    if found == true:
        return "exact"
    (a, a_scale), (b, b_scale) = found.split(), true.split()
    steps = (synth.NOTES.index(a) - synth.NOTES.index(b)) % 12
    if a_scale != b_scale and steps == (9 if b_scale == "major" else 3):
        return "relative"
    return "fifth" if a_scale == b_scale and steps in (5, 7) else "wrong"


def synthetic(job):
    rhythm, bpm, root, minor, seed = job
    found = tempo_and_key(synth.track(rhythm, bpm, root, minor, seed=seed))
    return rhythm, tempo_verdict(found["bpm"], bpm), key_verdict(found["key"], f"{synth.NOTES[root]} {'minor' if minor else 'major'}")


def beatless(job):
    return job[0], tempo_and_key(synth.beatless(job[0], seed=job[1]))


def real(path):
    data = subprocess.run(["ffmpeg", "-v", "error", "-t", "600", "-i", str(path), "-ac", "1", "-ar", "44100", "-f", "f32le", "-"],
                          capture_output=True, check=True).stdout
    return int(path.stem), tempo_and_key(np.frombuffer(data, np.float32))


def main():
    jamendo = Path(sys.argv[1]) / "data/jamendo"
    # Fractional tempi too; seeds differ from those the thresholds were looked at with.
    jobs = [(r, b + 0.37 * (i % 3), (i * 5 + b // 5 + 3) % 12, (i + b // 5) % 2 == 1, 1000 + 31 * i + b)
            for i, r in enumerate(synth.RHYTHMS) for b in range(60, 181, 5)]
    mark = {"exact": ".", "half/double": "2", "wrong": "X", "null": "0"}
    with ProcessPoolExecutor(int(sys.argv[2]) if len(sys.argv) > 2 else 6) as pool:
        rows = list(pool.map(synthetic, jobs))
        print("synthesised, 60 to 180 BPM in steps of 5: . exact (1 %), 2 half/double, X wrong, 0 null")
        for rhythm in synth.RHYTHMS:
            print(f"  {rhythm:26s}", "".join(mark[t] for r, t, _ in rows if r == rhythm))
        print("  tempo", dict(Counter(t for _, t, _ in rows)), " key", dict(Counter(k for _, _, k in rows)))
        flat = list(pool.map(beatless, [(k, s) for k in ("pad", "rubato piano", "wind", "drone") for s in range(100, 110)]))
        for kind in dict(flat):
            print(f"  without beat, {kind}: tempo given {sum(f['bpm'] is not None for k, f in flat if k == kind)}/10, "
                  f"key given {sum(f['key'] is not None for k, f in flat if k == kind)}/10")
        found = dict(pool.map(real, sorted((jamendo / "opus").glob("*.opus")), chunksize=4))
    print("real, tempo:", dict(Counter(tempo_verdict(found[i]["bpm"], b, 0.02) for i, b in REAL_BPM.items())),
          [(i, b, found[i]["bpm"]) for i, b in REAL_BPM.items() if found[i]["bpm"]])
    print("real, key:", dict(Counter(key_verdict(found[i]["key"], k) for i, k in REAL_KEY.items())))
    with open(jamendo / "valid.tsv") as f:
        genres = {int(r["id"]): set(ast.literal_eval(r["genres"])) for r in csv.DictReader(f, delimiter="\t")}
    for name, wanted in GENRES.items():
        part = [f for i, f in found.items() if genres[i] & wanted]
        bpm = np.array([f["bpm"] for f in part if f["bpm"]])
        print(f"{name}: {len(part)} tracks, tempo given {len(bpm) / len(part):.0%}, of these a whole number "
              f"{np.mean(np.abs(bpm - np.round(bpm)) < 0.05):.0%} (chance 10 %); key given {np.mean([f['key'] is not None for f in part]):.0%}")


main()
