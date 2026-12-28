"""15 window embeddings per Jamendo track of the spike -> work/jamendo/<id>.npy (resumable).

usage: embed_jamendo.py <spike dir>
Runs on a GPU if the Python environment has one; check_embedding.py shows that the vectors are the same.
"""
import csv
import subprocess
import sys
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import numpy as np
import torch
sys.path.insert(0, str(Path(__file__).parent.parent))
from clap_audio import MODEL_RATE, ClapAudio, windows

COUNT, MAX_SECONDS = 15, 600  # the service looks at the first 10 minutes too
OUT = Path(__file__).parent.parent / "work/jamendo"
DEVICE = "cuda" if torch.cuda.is_available() else "cpu"


def features(model, path):
    raw = subprocess.run(["ffmpeg", "-v", "error", "-t", str(MAX_SECONDS), "-i", str(path), "-ac", "1", "-ar",
                          str(MODEL_RATE), "-f", "s16le", "-"], capture_output=True, check=True).stdout
    clips = windows(np.frombuffer(raw, np.int16).astype(np.float32) / 32768, MODEL_RATE, COUNT)
    return model.features(clips, sampling_rate=MODEL_RATE, return_tensors="pt")["input_features"] if clips else None


@torch.inference_mode()
def embed(model, x):
    vectors = []
    for part in x.split(5):
        part = part.to(DEVICE)
        out = model.model(input_features=part, is_longer=torch.zeros(len(part), 1, dtype=torch.bool, device=DEVICE)).audio_embeds
        vectors.append(torch.nn.functional.normalize(out, dim=1).cpu())
    return torch.cat(vectors).numpy()


def main():
    opus = Path(sys.argv[1]) / "data/jamendo/opus"
    OUT.mkdir(parents=True, exist_ok=True)
    model = ClapAudio()
    model.model.to(DEVICE)
    with open(opus.parent / "valid.tsv") as f:
        ids = [r["id"] for r in csv.DictReader(f, delimiter="\t")]
    todo = [i for i in sorted(ids, key=int) if (opus / f"{i}.opus").exists() and not (OUT / f"{i}.npy").exists()]
    with ThreadPoolExecutor(4) as pool:
        for start in range(0, len(todo), 16):
            part = todo[start:start + 16]
            for track, x in zip(part, pool.map(lambda i: features(model, opus / f"{i}.opus"), part)):
                np.save(OUT / f"{track}.npy", np.zeros((0, 512), np.float32) if x is None else embed(model, x))
    print("done", len(todo), flush=True)


main()
