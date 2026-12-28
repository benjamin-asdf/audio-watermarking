"""Step 2: which tags to suggest from which similarity on. usage: select_tags.py <spike dir>

A tag gets the lowest threshold from which on at least `target` of its suggestions were right on the
tuning tracks. That alone would drop every style that is rare on Jamendo (hip hop, techno), however well
the model hears it, and other catalogues have another mix. So a tag also qualifies from the similarity
that only MAX_FALSE of the tracks without the label reach, if it is then right MIN_LIFT times as often as
the label occurs. A tag that meets neither is not suggested. `target` and the maximum number per
category are chosen by cross-validation over the artists of the tuning half (F0.5: a wrong
suggestion costs more than a missing one). The other half of the artists only serves the report.
"""
import sys
import numpy as np
from sklearn.model_selection import GroupKFold
from tag_data import HERE, load, mean_embedding, pick
from tune_tags import aucs
from vocabulary import VOCABULARY

WINDOWS = 5
PROMPT = {"genre": "all", "mood": "all", "instrument": "library"}
TARGETS, MOST = (0.4, 0.5, 0.6), (1, 2, 3, 5)  # below 0.4 a suggestion is noise to the producer
MAX_FALSE, MIN_LIFT = 0.05, 4
MIN_LABELLED, MIN_RIGHT = 5, 3


def thresholds(z, y, target):
    out = np.full(z.shape[1], np.inf)
    for j in range(z.shape[1]):
        if y[:, j].sum() < MIN_LABELLED:
            continue
        order = np.argsort(-z[:, j])
        right = np.cumsum(y[order, j])
        ok = np.flatnonzero((right / np.arange(1, len(order) + 1) >= target) & (right >= MIN_RIGHT))
        if len(ok):
            out[j] = z[order[ok[-1]], j]
        limit = np.quantile(z[~y[:, j], j], 1 - MAX_FALSE)
        given = z[:, j] >= limit
        if (given & y[:, j]).sum() >= MIN_RIGHT and y[given, j].mean() >= MIN_LIFT * y[:, j].mean():
            out[j] = min(out[j], limit)
    return out


def suggested(z, limits, most):
    s = np.where(z >= limits, z, -np.inf)
    rank = np.argsort(np.argsort(-s, axis=1), axis=1)
    return (rank < most) & np.isfinite(s)


def quality(chosen, y):
    right = (chosen & y).sum()
    p, r = right / max(1, chosen.sum()), right / y.sum()
    some = chosen.any(1)
    return {"precision": p, "recall": r, "f0.5": 1.25 * p * r / max(1e-9, 0.25 * p + r), "per track": chosen.sum(1).mean(),
            "tracks without": np.mean(~some), "tracks with one right, of those with any": np.mean((chosen & y).any(1)[some]) if some.any() else 0}


def choose(z, y, artists):
    rules = []
    for target in TARGETS:
        for most in MOST:
            chosen = np.zeros_like(y)
            for fit, held in GroupKFold(5).split(z, y, artists):
                chosen[held] = suggested(z[held], thresholds(z[fit], y[fit], target), most)
            q = quality(chosen, y)
            print(f"  cv target {target} most {most}: P {q['precision']:.2f} R {q['recall']:.2f} F0.5 {q['f0.5']:.3f}")
            rules.append((q["f0.5"], q["recall"], target, most))
    top = max(rules)[0]
    return max((r for r in rules if r[0] >= top - 0.02), key=lambda r: r[1])[2:]  # smaller differences are noise


def by_chance(chosen, y, rng):
    """Precision of the same suggestions handed to random other tracks."""
    return np.mean([(chosen[rng.permutation(len(y))] & y).sum() / max(1, chosen.sum()) for _ in range(200)])


def main():
    rows, windows, labels, tune = load(sys.argv[1])
    artists = np.array([r["artist_id"] for r in rows])
    text, emb = np.load(HERE / "work/text.npz"), mean_embedding(pick(windows, WINDOWS))
    rng, out = np.random.default_rng(0), {}
    show = lambda q: ", ".join(f"{k} {v:.2f}" for k, v in q.items())
    for category, tags in VOCABULARY.items():
        y, names = labels[category], list(tags)
        vectors = text[f"{PROMPT[category]}/{category}"]
        s = emb @ vectors.T
        mean, std = s[tune].mean(0), s[tune].std(0)
        z, seen = (s - mean) / std, y.any(1)  # a track without any label of the category says nothing about it
        a, b = tune & seen, ~tune & seen
        print(f"\n{category}: tuning {a.sum()} tracks, test {b.sum()}")
        target, most = choose(z[a], y[a], artists[a])
        limits = thresholds(z[a], y[a], target)
        chosen = suggested(z, limits, most)
        print(f"  rule: at most {most}, target precision {target}, {np.isfinite(limits).sum()} of {len(names)} tags")
        print("  test:", show(quality(chosen[b], y[b])), f"| precision by chance {by_chance(chosen[b], y[b], rng):.2f}")
        artists_b, boot = np.unique(artists[b]), []
        index = {x: np.flatnonzero(artists[b] == x) for x in artists_b}
        for _ in range(1000):
            i = np.concatenate([index[x] for x in rng.choice(artists_b, len(artists_b))])
            c, l = chosen[b][i], y[b][i]
            boot.append(((c & l).sum() / max(1, c.sum()), (c & l).sum() / l.sum()))
        print("  95 % intervals over artists: precision {:.2f}-{:.2f}, recall {:.2f}-{:.2f}".format(*np.percentile(boot, [2.5, 97.5], axis=0).T.ravel()))
        k = np.argsort(-y[a].sum(0))[:1]
        always = np.zeros_like(y); always[:, k] = True
        print(f"  for comparison, always '{names[k[0]]}':", show(quality(always[b], y[b])))
        tested = aucs(s, y, ~tune)
        print(f"  mean AUC on the test half: {np.mean(list(tested.values())):.2f} ({len(tested)} tags)")
        for j in np.flatnonzero(np.isfinite(limits)):
            given = chosen[b][:, j]
            print(f"    {names[j]:16s} z >= {limits[j]:5.2f}, AUC {tested.get(j, float('nan')):.2f}, suggested {given.sum():3d}, "
                  f"labelled {y[b][:, j].sum():3d}, right {(given & y[b][:, j]).sum():3d}, "
                  f"lift {y[b][given, j].mean() / max(1e-9, y[b][:, j].mean()) if given.any() else 0:.1f}")
        out[category] = dict(vectors=vectors, mean=mean, std=std, limits=limits, most=most)
    np.savez(HERE / "work/selection.npz", **{f"{c}/{k}": v for c, d in out.items() for k, v in d.items()})


if __name__ == "__main__":
    main()
