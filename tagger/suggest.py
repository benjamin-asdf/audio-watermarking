"""Tag suggestions: similarity of the track to every tag's text, against thresholds measured on
MTG-Jamendo (eval/select_tags.py). Everything about the tags comes precomputed from tags.npz."""
import math
from pathlib import Path

import essentia.standard as es
import numpy as np

from clap_audio import MODEL_RATE, WINDOW_SECONDS, ClapAudio, windows

TAGS = Path(__file__).parent / "tags.npz"
WINDOWS = 5
CATEGORIES = ("genre", "mood", "instrument")


class Suggester:
    def __init__(self, tags=TAGS):
        self.model = ClapAudio()
        with np.load(tags) as f:
            self.tags = {c: {k: f[f"{c}/{k}"] for k in ("names", "vectors", "mean", "std", "limits", "most")} for c in CATEGORIES}

    def embedding(self, wave, rate):
        """Unit vector of the whole track, None for silence."""
        size, vectors = MODEL_RATE * WINDOW_SECONDS, []
        for clip in windows(wave, rate, WINDOWS):
            if rate != MODEL_RATE:
                clip = es.Resample(inputSampleRate=rate, outputSampleRate=MODEL_RATE)(np.ascontiguousarray(clip))
                clip = np.pad(clip[:size], (0, max(0, size - len(clip))))
            vectors.append(self.model.embed(clip))
        if not vectors:
            return None
        mean = np.mean(vectors, axis=0)
        return mean / np.linalg.norm(mean)

    def tags_of(self, embedding):
        out = []
        for category, t in self.tags.items():
            z = (t["vectors"] @ embedding - t["mean"]) / t["std"]
            best = [j for j in np.argsort(-z) if z[j] >= t["limits"][j]][:int(t["most"])]
            # Share of the reference tracks that are less like this tag (normal approximation).
            out += [{"category": category, "tag": str(t["names"][j]), "score": round(0.5 * (1 + math.erf(z[j] / math.sqrt(2))), 2)} for j in best]
        return out

    def suggestions(self, wave, rate):
        embedding = self.embedding(wave, rate)
        return [] if embedding is None else self.tags_of(embedding)
