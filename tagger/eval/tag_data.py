"""Jamendo tracks of the spike as matrices: window embeddings, labels in our vocabulary, artist split."""
import ast
import csv
import hashlib
import sys
from pathlib import Path
import numpy as np
HERE = Path(__file__).parent.parent
sys.path.insert(0, str(HERE))
from vocabulary import VOCABULARY

COLUMNS = {"genre": "genres", "mood": "moods", "instrument": "instruments"}


def load(spike):
    with open(Path(spike) / "data/jamendo/valid.tsv") as f:
        rows = [r for r in csv.DictReader(f, delimiter="\t") if (HERE / f"work/jamendo/{r['id']}.npy").exists()]
    rows = sorted(rows, key=lambda r: int(r["id"]))
    windows = [np.load(HERE / f"work/jamendo/{r['id']}.npy") for r in rows]
    keep = [i for i, w in enumerate(windows) if len(w)]
    rows, windows = [rows[i] for i in keep], [windows[i] for i in keep]
    # Half of the artists, by a hash of their id, so the split does not depend on the order of anything.
    tune = np.array([hashlib.sha256(r["artist_id"].encode()).digest()[0] % 2 == 0 for r in rows])
    labels = {}
    for category, tags in VOCABULARY.items():
        given = [set(ast.literal_eval(r[COLUMNS[category]])) for r in rows]
        labels[category] = np.array([[bool(g & set(names)) for _, names in tags.values()] for g in given])
    return rows, windows, labels, tune


def pick(windows, count):
    """The windows `count` evenly spread ones would have been, out of the 15 (1, 3, 5 or 15)."""
    step = 15 // count
    return [w[step // 2::step] if len(w) == 15 else w for w in windows]


def mean_embedding(windows):
    m = np.array([w.mean(0) for w in windows])
    return m / np.linalg.norm(m, axis=1, keepdims=True)
