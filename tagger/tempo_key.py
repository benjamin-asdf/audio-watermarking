"""BPM and key by signal analysis (Essentia, AGPL-3.0, no trained models). None rather than a guess."""
import essentia
import essentia.standard as es
import numpy as np

essentia.log.infoActive = essentia.log.warningActive = False

RATE = 44100
TEMPO_SECONDS = 120       # from the middle of the track; the estimator takes about 1 s per minute of audio
MIN_TEMPO_SECONDS = 10
TEMPO_RANGE = (40, 210)    # what the estimator searches
MIN_CONFIDENCE = 1.5      # Essentia's own scale from 0 to 5.3; it calls 1.5 and more good
MIN_STEADINESS = 0.8      # share of the beats' phase that one constant tempo explains
STEADY_BEATS = 48
MIN_KEY_STRENGTH = 0.8


def steady_tempo(ticks, bpm):
    """(tempo within 3 % of bpm that fits the beats best, how well from 0 to 1). The beats may shift
    over the track (breaks, cuts), so the fit is taken over stretches of 48 beats and averaged."""
    tempi = np.arange(bpm * 0.97, bpm * 1.03, 0.02)
    phases = np.exp(2j * np.pi * np.outer(tempi, ticks) / 60)
    n = min(STEADY_BEATS, len(ticks))
    sums = np.cumsum(np.pad(phases, ((0, 0), (1, 0))), axis=1)
    fit = np.abs(sums[:, n:] - sums[:, :-n]).mean(axis=1) / n
    best = int(np.argmax(fit))
    return float(tempi[best]), float(fit[best])


def tempo(wave):
    if len(wave) < MIN_TEMPO_SECONDS * RATE:
        return None
    size = min(len(wave), TEMPO_SECONDS * RATE)
    start = (len(wave) - size) // 2
    bpm, ticks, confidence, _, _ = es.RhythmExtractor2013(method="multifeature")(wave[start:start + size].copy())
    # Digital silence yields hundreds of beats per minute with full confidence.
    if confidence < MIN_CONFIDENCE or len(ticks) < 8 or not TEMPO_RANGE[0] <= bpm <= TEMPO_RANGE[1]:
        return None
    bpm, steadiness = steady_tempo(ticks, bpm)
    return round(bpm, 1) if steadiness >= MIN_STEADINESS else None


FLATS = {"D#": "Eb", "G#": "Ab", "A#": "Bb"}


def key(wave):
    note, scale, strength = es.KeyExtractor(profileType="bgate")(wave)
    return f"{FLATS.get(note, note)} {scale}" if strength >= MIN_KEY_STRENGTH else None


def tempo_and_key(wave):
    """wave: mono float32 at 44.1 kHz."""
    return {"bpm": tempo(wave), "key": key(wave)}
