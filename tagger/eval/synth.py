"""Synthesised tracks with known tempo and key. Everything is generated here, no samples."""
import numpy as np

RATE = 44100
NOTES = ["C", "C#", "D", "Eb", "E", "F", "F#", "G", "Ab", "A", "Bb", "B"]
MAJOR, MINOR = [0, 2, 4, 5, 7, 9, 11], [0, 2, 3, 5, 7, 8, 10]

# One bar as steps; drums: k kick, s snare, h hat, r rimshot. `steps` per beat, `beats` per bar.
# The tempo is the one a producer would write into the project: the beat, not the hat.
RHYTHMS = {
    "four-on-floor": dict(beats=4, steps=4, k=[0, 4, 8, 12], s=[4, 12], h=[2, 6, 10, 14]),
    "rock": dict(beats=4, steps=4, k=[0, 8, 10], s=[4, 12], h=range(0, 16, 2)),
    "pop-ballad": dict(beats=4, steps=4, k=[0, 6, 8], s=[4, 12], h=range(0, 16, 4)),
    "hip-hop swing": dict(beats=4, steps=4, k=[0, 7, 10], s=[4, 12], h=range(0, 16, 2), swing=0.16),
    "breakbeat": dict(beats=4, steps=4, k=[0, 2, 10, 11], s=[4, 7, 9, 12, 15], h=range(0, 16, 2)),
    "bossa": dict(beats=4, steps=4, k=[0, 3, 8, 11], r=[0, 3, 6, 10, 13], h=range(16)),
    "waltz": dict(beats=3, steps=2, k=[0], s=[2, 4], h=range(6)),
    "shuffle 12/8": dict(beats=4, steps=3, k=[0, 6], s=[3, 9], h=[0, 2, 3, 5, 6, 8, 9, 11]),
    "reggaeton": dict(beats=4, steps=4, k=[0, 4, 8, 12], s=[3, 6, 11, 14], h=range(0, 16, 2)),
    "piano, no drums": dict(beats=4, steps=2, arp=True),
    "strummed guitar, no drums": dict(beats=4, steps=4, strum=[0, 4, 6, 10, 12, 14]),
}


def envelope(n, attack, decay):
    t = np.arange(n) / RATE
    return np.minimum(1, t / attack) * np.exp(-t / decay)


def kick(rng):
    n = int(0.25 * RATE); t = np.arange(n) / RATE
    return np.sin(2 * np.pi * (45 * t + 12 * (1 - np.exp(-t / 0.03)) * 0.3)) * envelope(n, 0.001, 0.09)


def snare(rng):
    n = int(0.2 * RATE); t = np.arange(n) / RATE
    return (0.6 * rng.standard_normal(n) * 0.5 + 0.4 * np.sin(2 * np.pi * 190 * t)) * envelope(n, 0.001, 0.06)


def hat(rng):
    n = int(0.06 * RATE)
    return np.diff(rng.standard_normal(n + 1)) * 0.12 * envelope(n, 0.0005, 0.015)


def rim(rng):
    n = int(0.05 * RATE); t = np.arange(n) / RATE
    return 0.5 * np.sin(2 * np.pi * 1700 * t) * envelope(n, 0.0005, 0.01)


def tone(midi, seconds, decay, harmonics=6, attack=0.005):
    n = int(seconds * RATE); t = np.arange(n) / RATE
    f = 440 * 2 ** ((midi - 69) / 12)
    return sum(np.sin(2 * np.pi * f * h * t) / h ** 1.5 for h in range(1, harmonics + 1)) * envelope(n, attack, decay)


def add(out, start, sound, gain):
    start = max(0, int(start * RATE))
    if start < len(out):
        end = min(len(out), start + len(sound))
        out[start:end] += gain * sound[:end - start]


def chord(root, minor, degree):
    """Triad on a scale degree of the key, as MIDI notes around C3."""
    scale = MINOR if minor else MAJOR
    return [48 + root + scale[(degree + k) % 7] + 12 * ((degree + k) // 7) for k in (0, 2, 4)]


def track(rhythm, bpm, root=0, minor=True, seconds=60, seed=0, noise=0.003, human_ms=4):
    """Drums, bass and chords. The last quarter drops the drums for four bars, like a break."""
    rng = np.random.default_rng(seed)
    r = RHYTHMS[rhythm]
    beat = 60 / bpm
    step, bar = beat / r["steps"], beat * r["beats"]
    out = np.zeros(int(seconds * RATE))
    progression = [0, 5, 3, 4] if minor else [0, 4, 5, 3]
    hits = {"k": (kick, 0.9), "s": (snare, 0.6), "h": (hat, 0.5), "r": (rim, 0.4)}
    late = lambda s: r.get("swing", 0) * beat / 2 * (s % 4 == 2) + rng.normal(0, human_ms / 1000)
    for b in range(int(seconds / bar) + 1):
        notes = chord(root, minor, progression[b % 4])
        t0 = b * bar
        silent_drums = 0.7 * seconds < t0 < 0.7 * seconds + 4 * bar
        for name, (sound, gain) in hits.items():
            for s in () if silent_drums else r.get(name, ()):
                add(out, t0 + s * step + late(s), sound(rng), gain * rng.uniform(0.85, 1))
        if r.get("arp"):
            for s in range(r["beats"] * r["steps"]):
                add(out, t0 + s * step + late(s), tone(notes[s % 3] + 12 * (1 + s % 2), 1.2, 0.35), 0.25 if s % 2 else 0.35)
        if "strum" in r:
            for s in r["strum"]:
                for i, note in enumerate(notes):
                    add(out, t0 + s * step + late(s) + 0.008 * i, tone(note + 12, 0.8, 0.25), 0.2 if s % 4 else 0.3)
        for i, note in enumerate(notes):
            add(out, t0, tone(note + 12, bar, bar, 4, 0.05), 0.08)
        add(out, t0, tone(notes[0] - 12, beat * 1.5, 0.4), 0.35)
    out += noise * rng.standard_normal(len(out))
    return (0.7 * out / np.max(np.abs(out))).astype(np.float32)


def beatless(kind, seconds=60, seed=0):
    """Audio without a tempo: the right answer is null."""
    rng = np.random.default_rng(seed)
    n = int(seconds * RATE)
    out = np.zeros(n)
    if kind == "pad":  # chords fading into each other at irregular times
        t = 0.0
        while t < seconds:
            length = rng.uniform(6, 14)
            for note in rng.choice([45, 48, 52, 55, 57, 60, 64], 3, replace=False):
                x = tone(note, length, 1e9, 5, 2.0)
                add(out, t, x * np.minimum(1, np.linspace(length / 3, 0, len(x))), 0.2)
            t += length * 0.7
    elif kind == "rubato piano":
        t = 0.0
        while t < seconds:
            add(out, t, tone(rng.choice([57, 60, 62, 64, 67, 69, 72]), 2, 0.6), rng.uniform(0.2, 0.5))
            t += rng.lognormal(np.log(0.5), 0.6)
    elif kind == "wind":
        x = np.fft.rfft(rng.standard_normal(n))
        out = np.fft.irfft(x / np.maximum(1, np.arange(len(x)) / 3000), n) * (1 + 0.6 * np.sin(np.arange(n) / RATE * 0.7))
    elif kind == "drone":
        out = tone(33, seconds, 1e9, 12, 1) * (1 + 0.3 * np.interp(np.arange(n), np.linspace(0, n, 40), rng.standard_normal(40)))
    out += 0.002 * rng.standard_normal(n)
    return (0.6 * out / np.max(np.abs(out))).astype(np.float32)
