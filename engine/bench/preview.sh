#!/usr/bin/env bash
## Does the mark survive `wmark preview`, and what do previews cost?
## For every track: embed a random payload, preview the marked file, read the preview back.
## Usage: bench/preview.sh <track>...   (TSV on stdout; build wmark --release first)
set -euo pipefail
WMARK="$(dirname "$0")/../wmark/target/release/wmark"
D="$(mktemp -d)"
trap 'rm -rf "$D"' EXIT
rank() { jq -r --arg p "$1" '[.candidates[] | select(.payload == $p) | .rank][0] // "MISS"'; }

printf 'track\tsource\tseconds\tpreview\tkbit/s\tpreview_s\tstrength\trank\trank_clip15\n'
for t in "$@"; do
  p=$(od -An -N12 -tx1 /dev/urandom | tr -d ' \n')
  emb=$("$WMARK" embed "$t" "$D/m.wav" "$p" | jq -c '{strength, duration}')
  t0=$(date +%s.%N)
  dur=$("$WMARK" preview "$D/m.wav" "$D/p.mp3" | jq -r 'if (.peaks | length) == 800 then .duration else error("peaks") end')
  t1=$(date +%s.%N)
  r=$("$WMARK" detect "$D/p.mp3" | rank "$p")
  ## A visitor's recording of part of the preview: 15 s from 8 s, cut without re-encoding.
  ffmpeg -nostdin -v error -y -ss 8 -t 15 -i "$D/p.mp3" -c copy "$D/c.mp3"
  rc=$("$WMARK" detect "$D/c.mp3" | rank "$p")
  fmt() { ffprobe -v error -show_entries stream=sample_rate,channels -of csv=p=0 "$1" | head -1; }
  printf '%s\t%s\t%.1f\t%s\t%.0f\t%.2f\t%s\t%s\t%s\n' "$(basename "$t" .wav)" "$(fmt "$D/m.wav")" "$dur" "$(fmt "$D/p.mp3")" \
    "$(awk -v b="$(stat -c %s "$D/p.mp3")" -v d="$dur" 'BEGIN{print b*8/d/1000}')" \
    "$(awk -v a="$t0" -v b="$t1" 'BEGIN{print b-a}')" "$(jq -r .strength <<<"$emb")" "$r" "$rc"
done
