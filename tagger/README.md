# Tagging service

Suggests tags, BPM and key for a track. Used by the server's analysis jobs (`WM_TAGGER_URL`); without
it those jobs fail with a clear message and everything else works.

```sh
uv venv --python 3.11 .venv && uv pip install --index-strategy unsafe-best-match -r requirements.txt
.venv/bin/python fetch_weights.py            # 0.78 GB download, keeps 0.28 GB in models/
.venv/bin/python service.py                  # http://127.0.0.1:8107
.venv/bin/python -m unittest test_service
docker build -t earmark-tagger . && docker run --memory 1g --cpus 2 -p 127.0.0.1:8107:8107 earmark-tagger
```

`WM_TAGGER_URL=http://127.0.0.1:8107` on the server; its `wmark` needs the `pcm` command.
The service has no authentication: keep it on localhost.

## Interface

`POST /analyse?rate=44100`, body: mono 16-bit little-endian samples, 1 second to 10 minutes →
`{"bpm": 126.0, "key": "D minor", "tags": [{"category", "tag", "score"}]}`; 422 `{"error"}` if there is
nothing to analyse. Any service that answers this way can replace it.

- The engine decodes (`wmark pcm`), so the service takes what marking takes, has no audio parser that
  could be attacked with a crafted file, and writes nothing to disk. Longer tracks: first 10 minutes.
- `score`: share of the reference tracks that are less like this tag. It is not a probability.

## Parts and licences

| Part | Licence |
|---|---|
| Weights `laion/larger_clap_music_and_speech`, revision `195c3a3e68fa…`, SHA-256 of `pytorch_model.bin` `b73c5e596fda5b29b522a1ab3f0842977fe2b147bf8b78c2ec5f7ae6267038a1` (checked by `fetch_weights.py`) | Apache-2.0 |
| Essentia, only its signal analysis for BPM and key | AGPL-3.0-only; fits our AGPL-3.0-or-later and commercial hosting, as long as the source stays offered. Its separate trained models are non-commercial and are not used |
| PyTorch, transformers | BSD-3, Apache-2.0 |

Also considered for BPM: librosa (ISC) was exact on 119 of 275 synthesised tracks, Essentia on 182
(within 4 %). madmom's models are non-commercial.

`tags.npz` holds the text embeddings of `vocabulary.py`, and per tag the mean and spread of the
similarity and one threshold, all measured on MTG-Jamendo. Nothing is trained on its labels: the
metadata is CC BY-NC-SA 4.0, so a classifier trained on it must not be shipped here.

**Open before commercial use:** the dataset's README allows any use of MTG-Jamendo only for
non-commercial research, everything else needs written permission from Jamendo. Whether that covers
thresholds measured on it is not clear. The clean way out is to ask Jamendo, or to measure `mean`,
`std` and `limits` again on tracks we may use; code, weights and text embeddings are not affected.

## Quality of the tags

1016 tracks of the MTG-Jamendo validation set, split by artist: one half chose prompts, number of
windows, rules and thresholds, these numbers come from the other half. Tracks count for a category
if they have a label in it.

| | Precision (95 %) | by chance | Recall | Suggestions per track | Suggested tags of vocabulary | Mean ROC-AUC, all tags |
|---|---|---|---|---|---|---|
| Genre, 477 tracks | 0.48 (0.45–0.52) | 0.19 | 0.42 | 2.0, at most 3 | 24 of 42 | 0.82 |
| Instrument, 280 tracks | 0.43 (0.36–0.51) | 0.24 | 0.20 | 1.3, at most 2 | 8 of 30 | 0.72 |
| Mood, 160 tracks | 0.38 (0.25–0.50) | 0.15 | 0.11 | 0.4, at most 2 | 3 of 26 | 0.62 |

- **Mood is weak.** Only relaxing, corporate and christmas are ever suggested; two tracks in three
  get none. "Emotional", "romantic", "dramatic" or "uplifting" were no better than chance.
- **Instruments are mostly piano and guitar.** Electric piano and percussion were suggested 10 and 6
  times and never matched a label; choir 38 times with one match.
- **Weak genres:** choral, metal, country, folk and deep house are suggested too often.
- **Never suggested**, because too few tracks carry the label or the model does not hear it: all
  other tags. They are there to be set by hand.
- Labels come from uploaders and are incomplete, so some "wrong" suggestions are right: true
  precision is probably higher, but how much is not known.
- The kind of rule was revised three times after looking at the test half, so its numbers are
  slightly flattering.
- 63 % of the tracks are ambient or classical. How well this carries over to a catalogue of
  production music is untested.

Repeat: `fetch_weights.py --text`, then in `eval/`: `embed_jamendo.py`, `text_embeddings.py`,
`tune_tags.py`, `select_tags.py`, `export_tags.py` (additionally needs `scikit-learn==1.9.1`).

## Quality of BPM and key

`eval/validate_tempo_key.py`. Null unless Essentia's confidence is at least 1.5 and one constant tempo
explains the beats; that tempo is then fitted to the beats and rounded to 0.1.

| | Exact (1 %) | Half/double | Wrong | Null |
|---|---|---|---|---|
| 275 synthesised tracks, 11 rhythms, 60 to 180 BPM | 180 | 95 | 0 | 0 |
| of these 75 to 145 BPM | 149 of 165 | 16 | 0 | 0 |
| 19 real tracks with the tempo in tag or title (2 %) | 4 | 0 | 0 | 15 |
| 40 synthesised pads, drones, wind, rubato | | | 0 given | 40 |

- **Below 75 and above 150 BPM the result is usually double or half.**
- Most of the 19 real tags cannot be right (390 BPM; 140, a sequencer's default, on ambient tracks).
  Independent hint: of 97 house, techno and trance tracks 85 % get a tempo, 79 % of these a whole
  number, as sequencers use (chance: 10 %).
- Classical gets a tempo in 25 % of the tracks, ambient in 43 %.
- **Key:** 272 of 275 synthesised tracks exact, 3 null. On 18 real, mostly classical tracks with the
  key in the title: 12 exact, 2 relative key, 1 a fifth off, 1 wrong, 2 null. The strength threshold
  was chosen on these 18. It hardly refuses: drones and random notes usually get a key too.

## Time and memory

Container on 2 threads, `eval/measure.sh`, Intel i5-14600. The production box is not measured.

| CPU threads | 4 min of audio | 10 min |
|---|---|---|
| 2 performance cores | 2.6 s | 2.8 s |
| 2 threads of one performance core | 3.2 s | 3.3 s |
| 2 efficiency cores | 6.2 s | 6.6 s |

The engine's decoding comes on top (106 MB for 3 minutes, 349 MB for 10 or more, before the service
starts working). The service holds 320 to 400 MB of its own plus the weights as file cache that the
kernel may drop; peak 755 MB including that cache. It runs with a limit of 768 MB and is killed at
512 MB. Give it a limit of 1 GB and plan **1 GB of free RAM**; ready 2 to 4 s after start. Image: 1.5 GB.
