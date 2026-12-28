#!/usr/bin/env bash
## Stops the test shop. With --purge also deletes its volumes, the mock image and generated keys.
set -euo pipefail
cd "$(dirname "$0")"
. ./state-dir.sh
if [ "${1:-}" = "--purge" ]; then
  docker compose down --volumes --rmi local
  rm -f "${EARMARK_WP_STATE:?}/db" "${EARMARK_WP_STATE:?}/admin" \
    "${EARMARK_WP_STATE:?}/api/store" "${EARMARK_WP_STATE:?}/api/read"
else
  docker compose down
fi
