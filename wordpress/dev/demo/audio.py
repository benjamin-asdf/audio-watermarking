#!/usr/bin/env python3
"""Synthesises one FLAC per demo track (chords, bass, noise drums, a song form), so that players and
waveforms have something real to show.  usage: audio.py <tracks.json> <out dir>"""
import hashlib, json, pathlib, subprocess, sys
import numpy as np

RATE = 22050
NOTES = {"C": 0, "C#": 1, "Db": 1, "D": 2, "Eb": 3, "E": 4, "F": 5, "F#": 6, "G": 7, "Ab": 8, "A": 9, "Bb": 10, "B": 11}


def tone(freq, t, bright):
    return sum(np.sin(2 * np.pi * freq * k * t) * bright ** k / k for k in range(1, 6))


def smooth(x, width):
    """Moving average of the same length."""
    padded = np.cumsum(np.concatenate([np.zeros(1), np.pad(x, (width // 2, width - width // 2 - 1), "edge")]))
    return (padded[width:] - padded[:-width]) / width


def form(sections, n, rng):
    """Loudness over the piece: intro, builds, breaks, ending."""
    levels = np.concatenate([[0.15], rng.choice([0.35, 0.55, 0.75, 0.95], sections - 2), [0.2]])
    levels[sections // 2] = 0.3
    levels[-2] = 1.0
    steps = np.repeat(levels, n // sections + 1)[:n]
    return smooth(steps, RATE // 2)


def render(title, bpm, key, genres, seconds):
    rng = np.random.default_rng(int(hashlib.sha256(title.encode()).hexdigest()[:8], 16))
    n = seconds * RATE
    t = np.arange(n) / RATE
    beat = 60 / (bpm or 60)
    root, scale = key.split()
    base = 110 * 2 ** ((NOTES[root] - 9) / 12)
    steps = {"minor": [0, 8, 3, 10], "major": [0, 7, 9, 5]}[scale]
    third = 3 if scale == "minor" else 4
    bar = np.floor(t / (4 * beat)).astype(int)
    out = np.zeros(n)
    bright = 0.35 if "Ambient" in genres or "Lofi" in genres else 0.7
    for i, step in enumerate(steps):
        mask = (bar % 4 == i).astype(float)
        mask = smooth(mask, 800)
        for semi in (0, third, 7):
            out += mask * 0.16 * tone(base * 2 ** ((step + semi) / 12), t, bright)
    phase = np.mod(t, beat) / beat
    if "Ambient" not in genres:
        out *= 0.45 + 0.55 * np.exp(-3 * phase)
        kick = np.sin(2 * np.pi * 55 * t) * np.exp(-9 * phase)
        half = np.mod(t + beat, 2 * beat) / (2 * beat)
        snare = rng.standard_normal(n) * np.exp(-14 * half)
        out += 0.5 * kick + 0.13 * snare
    else:
        out *= 0.6 + 0.4 * np.sin(2 * np.pi * t / 11 + 1)
    out *= form(max(6, seconds // 14), n, rng)
    edge = int(1.5 * RATE)
    out[:edge] *= np.linspace(0, 1, edge)
    out[-2 * edge:] *= np.linspace(1, 0, 2 * edge)
    return (out / np.abs(out).max() * 0.9 * 32767).astype("<i2")


def main():
    data = json.loads(pathlib.Path(sys.argv[1]).read_text())
    out = pathlib.Path(sys.argv[2])
    out.mkdir(parents=True, exist_ok=True)
    for i, (_, title, bpm, key, genres, _, _, _, seconds) in enumerate(data["tracks"]):
        pcm = render(title, bpm, key, genres, seconds)
        subprocess.run(["ffmpeg", "-v", "error", "-y", "-f", "s16le", "-ar", str(RATE), "-ac", "1", "-i", "-", str(out / f"{i:02}.flac")],
                       input=pcm.tobytes(), check=True)
    print(f"{len(data['tracks'])} tracks")


main()
