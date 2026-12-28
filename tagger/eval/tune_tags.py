"""Step 1, on the tuning half only: number of windows and prompt per category, by mean ROC-AUC.
usage: tune_tags.py <spike dir>"""
import sys
import numpy as np
from sklearn.metrics import roc_auc_score
from tag_data import HERE, load, mean_embedding, pick
from vocabulary import VOCABULARY

MIN_POSITIVE = 5


def aucs(scores, y, rows):
    y, s = y[rows], scores[rows]
    seen = y.any(1)  # a track without any label of the category says nothing about it
    y, s = y[seen], s[seen]
    return {j: roc_auc_score(y[:, j], s[:, j]) for j in range(y.shape[1]) if y[:, j].sum() >= MIN_POSITIVE}


def main():
    rows, windows, labels, tune = load(sys.argv[1])
    text = np.load(HERE / "work/text.npz")
    prompts = sorted({k.split("/")[0] for k in text})
    print(len(rows), "tracks, tuning", tune.sum(), "tracks of", len({r["artist_id"] for r, t in zip(rows, tune) if t}), "artists")
    for category in VOCABULARY:
        for count in (1, 3, 5, 15):
            emb = mean_embedding(pick(windows, count))
            line = {p: aucs(emb @ text[f"{p}/{category}"].T, labels[category], tune) for p in prompts}
            print(f"{category:10s} windows {count:2d}, {len(line['all'])} tags:", *(f"{p} {np.mean(list(a.values())):.3f}" for p, a in line.items()))


if __name__ == "__main__":
    main()
