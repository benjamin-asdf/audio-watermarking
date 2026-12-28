#!/usr/bin/env bash
## Fills an empty test shop (../up.sh) with 30 synthesised tracks, 6 albums and 2 playlists, to judge
## the looks. All sounds and covers are generated here.  usage: run.sh
set -euo pipefail
cd "$(dirname "$0")"
. ../state-dir.sh
work="${EARMARK_DEMO_DIR:-$HOME/.cache/earmark-demo}"
[ -f "$work/audio/29.flac" ] || python3 audio.py tracks.json "$work/audio"
node covers.mjs "$work/covers"
docker exec earmark-wp-cli rm -rf /tmp/demo
docker exec earmark-wp-cli mkdir -p /tmp/demo
for f in "$work/audio" "$work/covers" tracks.json import.php; do docker cp -q "$f" earmark-wp-cli:/tmp/demo/; done
docker cp -q "$EARMARK_WP_STATE/api/store" earmark-wp-cli:/tmp/demo/key
docker exec -u 0 earmark-wp-cli chmod -R a+rX /tmp/demo
../wp.sh eval-file /tmp/demo/import.php
docker exec -u 0 earmark-wp-cli rm -f /tmp/demo/key
