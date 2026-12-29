#!/usr/bin/env bash
## End-to-end timing on the live service: infra/perf.sh track.mp3 [...] (files are copied to the
## server, uploaded to 127.0.0.1 like the website does, then removed). See remote/perf.py.
. "$(dirname "$0")/_lib.sh"
[ $# -gt 0 ] || { echo "usage: infra/perf.sh file ..."; exit 2; }
scp -q -o BatchMode=yes "$INFRA_DIR/remote/smoke.py" "$REMOTE_HOST:/root/earmark-smoke.py"
scp -q -o BatchMode=yes "$INFRA_DIR/remote/perf.py" "$REMOTE_HOST:/root/earmark-perf.py"
remote "mkdir -p /root/earmark-perf-in"
scp -q -o BatchMode=yes "$@" "$REMOTE_HOST:/root/earmark-perf-in/"
names=(); for f in "$@"; do names+=("/root/earmark-perf-in/$(basename "$f")"); done
remote "timeout 1800 python3 /root/earmark-perf.py ${names[*]}; rm -rf /root/earmark-perf-in"
