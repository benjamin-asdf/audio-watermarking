# Earmark (working name): audio watermarking for artists

Live: https://benjamin-schwerdtner.de/earmark/

Artists mark their tracks with an inaudible ID on their own computer and attach a public record
(who, what, links, contact). Anyone who later finds the track, even re-encoded, cut, or
re-recorded, can look it up. Spec and decisions: [SPEC.md](SPEC.md).

## Layout

| Path | What |
|---|---|
| `engine/DESIGN.md` | Our clean-room watermark engine: literature, design, status |
| `engine/bench/` | Benchmark: engines × 10 tracks × 16 attacks (runs on gamelap) |
| `engine/wmark/` | Rust crate + CLI `wmark embed/detect/preview/pcm` (JSON). Currently wraps audiowmark; our own engine replaces its internals |
| `server/` | Clojure API: magic-link auth, works registry, payload issuing (HMAC tag), fingerprint match, OpenTimestamps |
| `tagger/` | Python service that suggests tags, BPM and key ([tagger/README.md](tagger/README.md)), optional |
| `ui/` | ClojureScript (shadow-cljs, reagent): website and desktop UI |
| `desktop/` | Tauri 2 shell around the UI and the `wmark` crate |
| `wordpress/earmark-store/` | WordPress plugin (WooCommerce store with player); ZIP: `wordpress/build-zip.sh`; test shop: `wordpress/dev/up.sh`, `down.sh`, demo catalogue `demo/run.sh`; checks: `e2e` (`npm test`), `integration.sh`, `perf.sh`, `zip-test.sh` |
| `infra/` | Deploy: Hetzner box behind benjamin-schwerdtner.de/earmark ([infra/README.md](infra/README.md)) |

## Dev

```sh
## Postgres (user-space cluster, port 5439)
pg_ctl -D ~/.local/share/audio-watermarking/pg -o "-p 5439 -k /tmp" -l ~/.local/share/audio-watermarking/pg.log start

## engine CLI (self-contained; the MP3 roundtrip test and tests/e2e.sh use ffmpeg for test inputs)
(cd engine/wmark && cargo build --release && cargo test --release)
## `wmark preview` compiles LAME and needs a C compiler; --no-default-features builds without it

## server on :8090 (login links are printed to stdout in dev)
## WM_CORS_ORIGINS: `cargo tauri dev` serves the UI from http://localhost:1430
(cd server && WM_CORS_ORIGINS=http://localhost:1430,http://127.0.0.1:1430 \
   WM_WMARK_CMD=$PWD/../engine/wmark/target/release/wmark clojure -M:run)
(cd server && clojure -M:test)
## upload load test: 6 × 200 MB at once; start the server with production's heap (clojure -J-Xmx512m -M:prod)
python3 server/e2e/uploads.py <base-url> <server log> <track.wav> <WM_JOBS_DIR> <the server's java.io.tmpdir>

## tag suggestions: start tagger/ (see its README) and add WM_TAGGER_URL=http://127.0.0.1:8107
## end to end: python3 server/e2e/analysis.py <base-url> <server-log> <track>...

## web UI → server/resources/public/js
(cd ui && npm install && npx shadow-cljs watch app)

## UI without the Clojure server: in-memory mock of the licence, key and works API on :8103
node ui/dev/mock-server.mjs          # sign in at /login#dev
NODE_PATH=<dir with playwright> node ui/e2e/account.mjs   # headless test, desktop and phone width

## desktop
ui/build-desktop.sh                  # UI into desktop/dist (EARMARK_API=… for another server)
(cd desktop/src-tauri && cargo tauri dev)
(cd desktop && npm ci && npm run tauri build)   # local installers
## Release installers (Linux, macOS, Windows) via GitHub Actions: push a tag desktop-v<version>
## (.github/workflows/desktop-release.yml); the site links /releases/latest.
## headless end-to-end test of the real app (Docker: WebKitGTK + Xvfb + tauri-driver):
## read a clip by drop; with a WAV and SERVER_LOG also sign in, mark by drop, register
SERVER_LOG=<dev server log> desktop/e2e/run.sh <clip.mp3> [<track.wav>]
## YouTube check, nothing is downloaded from YouTube: fake yt-dlp and a mock server on :8104
(cd desktop/src-tauri && cargo test --release)          # needs ffmpeg
(cd ui && npx shadow-cljs compile test && node .shadow-cljs/test.js)
desktop/e2e/run-youtube.sh                              # the real app, headless in Docker
(cd ui && npx shadow-cljs release app) && PLAYWRIGHT=<playwright-core dir> node desktop/e2e/web.mjs
```

Benchmark (gamelap): `engine/bench/setup-gamelap.sh`, `make-corpus.sh`, `run-all.sh`, then
`summarize.py` → `report.md`.

## Uploaded audio

| Way | What the server keeps |
|---|---|
| Desktop app | nothing: marking and reading happen on the user's computer |
| `POST /api/detect` (read a file on the website) | nothing: temp file, deleted before the answer |
| `POST /api/works/:id/embed` (mark on the website) | nothing: temp files, deleted before the answer goes out |
| `POST /api/works/:id/jobs`, `POST /api/purchases/:id/jobs` (marking queue) | the upload until the job ends, the marked copy and preview until the client deletes them, each at most about 24 h |
| `POST /api/works/:id/analysis` (tag suggestions) | the upload until the job ends; the suggestions stay with the work |

The queue lies in Postgres (table `jobs`) and in the directory `WM_JOBS_DIR` (default
`~/.local/share/audio-watermarking/jobs`, set to mode 700 at start; one directory per database).
Analyses wait behind marking jobs. One worker handles one file at a time and shares its lock with `/embed`, which answers 429 while a job
runs. Jobs cut off by a restart run again, at most 3 times in total. An account can have 5 jobs with
files on the server, finished ones included until they are deleted or expire. Uploads are refused
with 503 when the disk has less than 3 GB free.

Uploads (at most 300 MB) are streamed to disk and never lie in the heap; a missing login, a used-up
plan or a full queue is answered before the body is read. At most 20 uploads to `/detect` and `/embed`
run at a time, and one detection. The website's privacy page (`ui/src/wm/ui/privacy.cljs`, a draft
with open points) states these facts: change it together with the code.

## Limits per account

| What | Limit |
|---|---|
| Own licences | 50, their documents 100 MB in total over all versions |
| API keys | 20 that are not revoked |
| Marking jobs with files on the server | 5 |

`DELETE /api/me/licences/:id` removes an own licence with all versions; 409 while any version of a
work record or any purchase refers to it.

## Plans

Every account has a plan, `free` (10 marked tracks, no purchase IDs) or `pro` (300, purchase IDs), see
`wm.plans`. Limits are enforced only with `WM_ENFORCE_PLANS=true` (off by default, set in
`infra/remote/earmark.service`). They only refuse new things: existing tracks and purchases above the
limit stay fully usable. There is no payment; the operator changes the plan:

```sh
(cd server && clojure -J-Xmx128m -M -m wm.admin plan <email>)            # show, uses WM_DB_URL
(cd server && clojure -J-Xmx128m -M -m wm.admin plan <email> pro)        # or free
## on the server, as root: systemd reads the database URL, so it is never on a command line
systemd-run --quiet --pipe --wait --collect -p User=earmark -p EnvironmentFile=/opt/earmark/.env \
  -p Environment=HOME=/opt/earmark/home -p WorkingDirectory=/opt/earmark/code \
  /usr/local/bin/clojure -J-Xmx128m -M -m wm.admin plan <email> pro
```

## Business

Open source under the AGPL-3.0-or-later (`LICENSE`), including the engine (`engine/wmark`, our own
since the Rust port; audiowmark remains the benchmark baseline we measure against). Revenue comes
from the hosted registry: artists pay to register tracks, looking a file up stays free. What people pay for is the shared registry and its
proofs of date, which a copy of the code does not have. The AGPL makes anyone running a modified
copy as a service publish their changes; the site links its source in the footer, as the AGPL
requires for network use.
