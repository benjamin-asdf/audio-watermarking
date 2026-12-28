"""Downloads the CLAP weights once and keeps only the audio part.

usage: python fetch_weights.py [--from <local pytorch_model.bin>]

Source: laion/larger_clap_music_and_speech on Hugging Face, Apache-2.0, pinned to one revision and
checked against SHA-256 before anything reads it. Writes models/clap-audio.safetensors (0.29 GB).
With --text the text part is kept too, which only eval/text_embeddings.py needs.
"""
import argparse
import hashlib
import sys
import tempfile
import urllib.request
from pathlib import Path

import torch
from safetensors.torch import save_file

REPO = "laion/larger_clap_music_and_speech"
REVISION = "195c3a3e68faebb3e2088b9a79e79b43ddbda76b"
SHA256 = "b73c5e596fda5b29b522a1ab3f0842977fe2b147bf8b78c2ec5f7ae6267038a1"
URL = f"https://huggingface.co/{REPO}/resolve/{REVISION}/pytorch_model.bin"
MODELS = Path(__file__).parent / "models"
PARTS = {"audio": ("audio_model.", "audio_projection."), "text": ("text_model.", "text_projection.")}


def download(path):
    with urllib.request.urlopen(URL, timeout=60) as response, open(path, "wb") as out:
        while chunk := response.read(1 << 20):
            out.write(chunk)


def check(path):
    with open(path, "rb") as f:
        found = hashlib.file_digest(f, "sha256").hexdigest()
    if found != SHA256:
        sys.exit(f"wrong checksum: expected {SHA256}, got {found}")


def extract(path, part):
    state = torch.load(path, map_location="cpu", weights_only=True, mmap=True)
    MODELS.mkdir(exist_ok=True)
    out = MODELS / f"clap-{part}.safetensors"
    save_file({k: v.contiguous().clone() for k, v in state.items() if k.startswith(PARTS[part])}, out)
    out.chmod(0o644)  # the service runs as another user
    print(f"{out}: {out.stat().st_size / 1e9:.2f} GB")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--from", dest="source", type=Path, help="use this file instead of downloading")
    parser.add_argument("--text", action="store_true")
    args = parser.parse_args()
    with tempfile.TemporaryDirectory(dir=Path(__file__).parent) as directory:
        path = args.source
        if path is None:
            path = Path(directory) / "pytorch_model.bin"
            print(f"downloading {URL} (0.78 GB)", flush=True)
            download(path)
        check(path)
        extract(path, "audio")
        if args.text:
            extract(path, "text")


if __name__ == "__main__":
    main()
