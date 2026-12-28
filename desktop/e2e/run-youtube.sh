#!/usr/bin/env bash
## Headless end-to-end test of the YouTube check in the real desktop app: fake yt-dlp (no download
## from YouTube), mock server on port 8104, WebKitGTK under Xvfb in Docker.
## Needs docker, ffmpeg, node, tauri-driver. Results and screenshots: desktop/e2e/out/youtube.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
OUT="$HERE/out/youtube"
PAYLOAD=a1b2c3d4e5f60718293a4b5c
rm -rf "$OUT"; mkdir -p "$OUT/ui" "$OUT/fake"

make_audio() {
  (cd "$ROOT/engine/wmark" && cargo build -q --release)
  ## Chords from odd harmonics plus noise, 30 s.
  ffmpeg -v error -y -f lavfi -i "aevalsrc='0.1*exp(-4*mod(t,0.5))*(sin(1382*t)+sin(1742*t)+sin(2071*t)+sin(4146*t)/2+sin(5226*t)/3)+0.04*(2*random(0)-1)':s=44100:d=30" -ac 2 "$OUT/plain.wav"
  "$ROOT/engine/wmark/target/release/wmark" embed "$OUT/plain.wav" "$OUT/marked.wav" "$PAYLOAD" >/dev/null
  for f in plain marked; do
    ffmpeg -v error -y -i "$OUT/$f.wav" -c:a aac -b:a 128k -movflags +dash+frag_keyframe+empty_moov+default_base_moof "$OUT/fake/$f.m4a"
  done
  cp "$HERE/fake-yt-dlp.sh" "$OUT/fake/yt-dlp"
}

## Own UI folder and settings, so desktop/dist stays as it is. The CSP must allow the mock server,
## and the test closes the window through Tauri's API, which the shipped app does not permit.
build_app() {
  (cd "$ROOT/ui" && EARMARK_API=http://localhost:8104 npx shadow-cljs release desktop --config-merge "{:output-dir \"$OUT/ui/js\"}")
  cp "$ROOT/server/resources/public/index.html" "$ROOT/server/resources/public/style.css" "$OUT/ui/"
  (cd "$ROOT/desktop/src-tauri" && TAURI_CONFIG="$(printf '{"build":{"frontendDist":"%s"},"app":{"security":{"csp":"%s","capabilities":["default",{"identifier":"e2e","windows":["main"],"permissions":["core:window:allow-close"]}]}}}' "$OUT/ui" \
    "default-src 'self'; connect-src 'self' http://localhost:8104 https:; style-src 'self' 'unsafe-inline'")" cargo build -q --release)
}
build_app
make_audio

MARK_PAYLOAD=$PAYLOAD PORT=8104 node "$HERE/mock-server.mjs" >"$OUT/mock.log" 2>&1 &
MOCK=$!
trap 'kill $MOCK 2>/dev/null || true' EXIT

docker image inspect earmark-desktop-e2e >/dev/null 2>&1 || docker build -q -t earmark-desktop-e2e "$HERE"
docker image inspect earmark-desktop-e2e-youtube >/dev/null 2>&1 \
  || docker build -q -t earmark-desktop-e2e-youtube -f "$HERE/Dockerfile.youtube" "$HERE"
## --init collects killed processes, like the init of a real system.
docker run --rm --init --network host -u "$(id -u):$(id -g)" -e HOME=/tmp -e XDG_RUNTIME_DIR=/tmp \
  -v "$ROOT/desktop/src-tauri/target/release/earmark-desktop:/app/earmark-desktop:ro" \
  -v "$HOME/.cargo/bin/tauri-driver:/usr/local/bin/tauri-driver:ro" \
  -v "$HERE:/e2e:ro" -v "$OUT/fake:/fake" -v "$OUT:/out" \
  earmark-desktop-e2e-youtube sh -c '
    Xvfb :99 -screen 0 1024x900x24 >/dev/null 2>&1 &
    export DISPLAY=:99
    tauri-driver --port 4444 >/out/tauri-driver.log 2>&1 &
    sleep 2
    timeout 240 node /e2e/youtube.mjs'
