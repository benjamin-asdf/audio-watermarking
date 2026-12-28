"""Where does the time per window go?"""
import sys, time
from pathlib import Path
import numpy as np, torch
sys.path.insert(0, str(Path(__file__).parent.parent))
from clap_audio import ClapAudio
torch.set_num_threads(2)
m = ClapAudio(); x = (np.random.default_rng(0).standard_normal(480000) * .1).astype(np.float32)
m.embed(x)
t = time.perf_counter()
for _ in range(5): f = m.features(x, sampling_rate=48000, return_tensors="pt")["input_features"]
a = time.perf_counter()
with torch.inference_mode():
    for _ in range(5): m.model(input_features=f, is_longer=torch.zeros(1, 1, dtype=torch.bool))
b = time.perf_counter()
print(f"mel {(a - t) / 5:.3f} s, model {(b - a) / 5:.3f} s", f.shape, f.dtype)
