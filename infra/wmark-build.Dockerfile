## Build image for the server's wmark: Debian bookworm (glibc 2.36 ≤ the server's 2.39) plus cmake
## for libFLAC (libflac-sys builds it from source). Built and cached by build-wmark.sh.
FROM rust:1-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends cmake && rm -rf /var/lib/apt/lists/*
