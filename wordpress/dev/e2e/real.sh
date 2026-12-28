#!/usr/bin/env bash
## Shop end-to-end test against the real server and engine of this checkout.
## Needs docker, clojure, node, ffmpeg, the dev Postgres and a release build of engine/wmark.
## usage: WM_DB_URL=<jdbc url of a test database> real.sh <track.wav>
set -euo pipefail
cd "$(dirname "$0")"
ROOT=$(cd ../../.. && pwd)
TRACK=$(realpath "$1")
RUN=$(mktemp -d)
export COMPOSE_FILE=compose.yml:compose.real.yml EARMARK_WP_STATE="$HOME/.cache/earmark-wp-real"
SERVER=
stop() {
  [ -z "$SERVER" ] || kill -- "-$SERVER" 2>/dev/null || true
  [ -n "${KEEP:-}" ] || ../down.sh --purge >/dev/null 2>&1 || true
  rm -rf "$RUN"
}
trap stop EXIT
[ -d node_modules ] || npm ci --silent
../up.sh

## No calls to outside timestamp services.
mkdir "$RUN/bin" "$RUN/jobs"; printf '#!/bin/sh\nexit 1\n' > "$RUN/bin/ots"; chmod +x "$RUN/bin/ots"
(cd "$ROOT/server" && PATH="$RUN/bin:$PATH" WM_TSA_URLS=http://127.0.0.1:9 WM_BIND=172.31.247.1 WM_PORT=8110 \
  WM_PUBLIC_URL=http://172.31.247.1:8110 WM_SECRET_FILE="$RUN/secret" WM_JOBS_DIR="$RUN/jobs" \
  WM_WMARK_CMD="$ROOT/engine/wmark/target/release/wmark" exec setsid clojure -M:run) > "$RUN/server.log" 2>&1 &
SERVER=$!
for _ in $(seq 90); do curl -sf -o /dev/null http://172.31.247.1:8110/ && break; sleep 1; done
python3 make-key.py http://172.31.247.1:8110 "$RUN/server.log" "$RUN/key"
timeout 900 node real.mjs http://172.31.247.1:8110 "$RUN/key" "$TRACK" || true
echo "server errors: $(grep -c '^ERROR' "$RUN/server.log" || true)"
