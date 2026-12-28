"""Raw estimates of the candidate tempo estimators on synthesised tracks and on Jamendo tracks whose
producers wrote the tempo into the file -> work/tempo.json. usage: compare_tempo.py <spike dir> <tags.jsonl>"""
import json
import subprocess
import sys
import time
from concurrent.futures import ProcessPoolExecutor
from pathlib import Path
import essentia
import essentia.standard as es
import librosa
import numpy as np
sys.path.insert(0, str(Path(__file__).parent.parent))
import synth

essentia.log.infoActive = essentia.log.warningActive = False


def estimates(x):
    out, times = {}, {}
    t = time.perf_counter()
    bpm, ticks, confidence, _, intervals = es.RhythmExtractor2013(method="multifeature")(x)
    out["multi"], out["confidence"] = float(bpm), float(confidence)
    if len(intervals) > 4:
        m = np.median(intervals)
        out["tick_bpm"], out["steady"] = float(60 / m), float(np.mean(np.abs(intervals - m) < 0.04 * m))
    times["multi"] = time.perf_counter() - t; t = time.perf_counter()
    out["degara"] = float(es.RhythmExtractor2013(method="degara")(x)[0])
    times["degara"] = time.perf_counter() - t; t = time.perf_counter()
    out["percival"] = float(es.PercivalBpmEstimator()(x))
    times["percival"] = time.perf_counter() - t; t = time.perf_counter()
    y = librosa.resample(x, orig_sr=44100, target_sr=22050)
    out["librosa"] = float(np.atleast_1d(librosa.beat.beat_track(y=y, sr=22050)[0])[0])
    times["librosa"] = time.perf_counter() - t
    out["times"] = {k: round(v, 2) for k, v in times.items()}
    return out


def synthetic(job):
    rhythm, bpm, seed = job
    return {"set": "synth", "rhythm": rhythm, "bpm": bpm,
            **estimates(synth.track(rhythm, bpm, root=seed % 12, minor=bool(seed % 2), seed=seed))}


def null(job):
    kind, seed = job
    return {"set": "beatless", "rhythm": kind, "bpm": None, **estimates(synth.beatless(kind, seed=seed))}


def real(job):
    path, bpm = job
    raw = subprocess.run(["ffmpeg", "-v", "error", "-t", "600", "-i", path, "-ac", "1", "-ar", "44100", "-f", "f32le", "-"],
                         capture_output=True, check=True).stdout
    return {"set": "real", "rhythm": Path(path).stem, "bpm": bpm, **estimates(np.frombuffer(raw, np.float32))}


def main():
    opus = Path(sys.argv[1]) / "data/jamendo/opus"
    tagged = []
    for line in open(sys.argv[2]):
        row = json.loads(line)
        for k, v in row["t"].items():
            if k.upper() in ("TEMPO", "BPM (BEATS PER MINUTE)"):
                tagged.append((str(opus / row["f"]), float(v)))
    tempi = range(60, 181, 5)
    jobs = [(r, float(b) + 0.37 * (i % 3), 31 * i + b) for i, r in enumerate(synth.RHYTHMS) for b in tempi]
    with ProcessPoolExecutor(6) as pool:
        rows = list(pool.map(synthetic, jobs)) + list(pool.map(real, tagged)) + \
            list(pool.map(null, [(k, s) for k in ("pad", "rubato piano", "wind", "drone") for s in range(10)]))
    out = Path(__file__).parent.parent / "work/tempo.json"
    out.write_text(json.dumps(rows))
    print(len(rows), "rows")


main()
