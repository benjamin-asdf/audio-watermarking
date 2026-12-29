#!/usr/bin/env bash
## Builds the wmark CLI for the server inside Debian bookworm (glibc 2.36, runs on Ubuntu 24.04).
## Builds in a RAM-backed /tmp (4 GB cap) without the host's target dir, so it needs no disk space.
## Output: infra/build/wmark. Cargo registry cache: infra/build/cargo (gitignored).
. "$(dirname "$0")/_lib.sh"
mkdir -p "$INFRA_DIR/build/cargo"
docker build -q -t earmark-wmark-build - < "$INFRA_DIR/wmark-build.Dockerfile" >/dev/null
docker run --rm \
  -u "$(id -u):$(id -g)" \
  -e CARGO_HOME=/cargo \
  -v "$INFRA_DIR/build/cargo:/cargo" \
  -v "$PROJECT_ROOT/engine/wmark:/src:ro" \
  -v "$INFRA_DIR/build:/out" \
  --tmpfs /tmp:exec,size=4g \
  -w /tmp \
  earmark-wmark-build \
  sh -c 'mkdir /tmp/wmark && cd /src && cp -r Cargo.toml Cargo.lock src examples tests /tmp/wmark/ && cd /tmp/wmark && cargo build --release --locked && cp target/release/wmark /out/wmark'
echo "built $INFRA_DIR/build/wmark"
