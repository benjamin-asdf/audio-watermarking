#!/usr/bin/env bash
## Measures the music page of the running test shop with 2,000 extra tracks, then removes them.
set -uo pipefail
cd "$(dirname "$0")"
trap './wp.sh eval-file /tests/perf-clean.php' EXIT
./wp.sh eval-file /tests/perf.php || exit 1
url=$(./wp.sh eval 'echo Earmark_Store\Catalogue::page_url();')
[ -n "$url" ] || exit 0
for q in '' '?em_genre=perf-genre-3&em_bpm_min=90' '?em_q=river+glass' '?em_q=river+glass&em_part=1'; do
  for _ in 1 2 3 4 5; do curl -s -o /dev/null -w '%{time_total}\n' "$url$q"; done | sort -n | sed -n 3p | while read -r s; do echo "  over HTTP, median ${s} s: page$q"; done
done
