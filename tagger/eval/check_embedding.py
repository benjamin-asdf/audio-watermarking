"""Do our embeddings equal those of the spike (full ClapModel, same middle 30 s, three windows)?"""
import sys
from pathlib import Path
import numpy as np
sys.path.insert(0, str(Path(__file__).parent.parent))
from clap_audio import ClapAudio

spike = Path(sys.argv[1])
audio, ref = np.load(spike / "data/audio48k.npy", mmap_mode="r"), np.load(spike / "data/emb_clap.npz")["emb"]
model = ClapAudio()
for i in range(0, 1017, 200):
    wave = audio[i].astype(np.float32) / 32768
    mean = np.mean([model.embed(wave[s * 480000:(s + 1) * 480000]) for s in range(3)], 0)
    print(i, round(float(mean @ ref[i] / np.linalg.norm(mean) / np.linalg.norm(ref[i])), 6))
