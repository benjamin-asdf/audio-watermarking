"""Audio part of CLAP: windows of a track -> normalised embeddings."""
from pathlib import Path

import numpy as np
import torch
from safetensors.torch import load_file
from transformers import ClapAudioConfig, ClapAudioModelWithProjection, ClapFeatureExtractor

MODEL_RATE = 48000
WINDOW_SECONDS = 10
WEIGHTS = Path(__file__).parent / "models/clap-audio.safetensors"
SILENCE = 1e-3  # RMS, -60 dBFS


def windows(wave, rate, count):
    """Up to `count` windows of 10 s, evenly spread over the track, silent ones left out."""
    size = WINDOW_SECONDS * rate
    if len(wave) <= size:
        chosen = [np.resize(wave, size)] if len(wave) else []
    else:
        count = min(count, int(np.ceil(len(wave) / size)))
        starts = [int(np.clip((i + 0.5) / count * len(wave) - size / 2, 0, len(wave) - size)) for i in range(count)]
        chosen = [wave[s:s + size] for s in starts]
    return [w for w in chosen if np.sqrt(np.mean(np.square(w))) > SILENCE]


class ClapAudio:
    def __init__(self, weights=WEIGHTS):
        config = ClapAudioConfig(depths=[2, 2, 12, 2], hidden_size=1024, patch_embeds_hidden_size=128, projection_dim=512)
        self.model = ClapAudioModelWithProjection(config).eval()
        # assign: the weights stay a read-only mapping of the file, which the kernel can drop when RAM is short.
        missing, unexpected = self.model.load_state_dict(load_file(weights), strict=False, assign=True)
        if missing or unexpected:
            raise ValueError(f"weights do not fit the model: missing {missing}, unexpected {unexpected}")
        self.features = ClapFeatureExtractor(
            feature_size=64, sampling_rate=MODEL_RATE, hop_length=480, max_length_s=WINDOW_SECONDS, fft_window_size=1024,
            frequency_min=50, frequency_max=14000, truncation="rand_trunc", padding="repeatpad")

    @torch.inference_mode()
    def embed(self, clip):
        """One 10 s window at 48 kHz -> unit vector. One at a time keeps the memory peak low."""
        x = self.features(clip, sampling_rate=MODEL_RATE, return_tensors="pt")["input_features"]
        out = self.model(input_features=x, is_longer=torch.zeros(1, 1, dtype=torch.bool)).audio_embeds[0]
        return torch.nn.functional.normalize(out, dim=0).numpy()
