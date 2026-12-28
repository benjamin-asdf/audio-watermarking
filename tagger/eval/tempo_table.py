"""Table of work/tempo.json: exact (within 4 %), half/double, wrong, per estimator."""
import json
from collections import Counter
from pathlib import Path

rows = json.loads((Path(__file__).parent.parent / "work/tempo.json").read_text())


def verdict(found, true, tolerance=0.04):
    if found is None:
        return "null"
    near = lambda f: abs(found / (true * f) - 1) <= tolerance
    return "exact" if near(1) else "half/double" if near(2) or near(0.5) else "wrong"


if __name__ == "__main__":
    for group in ("synth", "real"):
        part = [r for r in rows if r["set"] == group]
        for e in ("multi", "tick_bpm", "degara", "percival", "librosa"):
            print(group, len(part), f"{e:9s}", dict(Counter(verdict(r.get(e), r["bpm"]) for r in part)))
    for r in rows:
        if r["set"] != "synth":
            print(r["set"], r["rhythm"], r["bpm"], {k: round(v, 2) for k, v in r.items() if isinstance(v, float) and k != "bpm"})
    print({k: round(sum(r["times"][k] for r in rows) / len(rows), 2) for k in rows[0]["times"]})
