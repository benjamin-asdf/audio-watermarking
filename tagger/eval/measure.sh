#!/usr/bin/env bash
## Time and memory of the container on 2 CPUs. usage: measure.sh <image> <cpuset> <memory> <pcm file>...
set -euo pipefail
image=$1 cpus=$2 memory=$3; shift 3
name=earmark-tagger-measure
docker run -d --rm --name $name --cpuset-cpus "$cpus" --memory "$memory" --memory-swap "$memory" -p 127.0.0.1:8107:8107 "$image" >/dev/null
trap 'docker stop -t 5 $name >/dev/null' EXIT
start=$(date +%s%N)
for _ in $(seq 240); do curl -fs -o /dev/null http://127.0.0.1:8107/health && break; sleep 0.25; done
echo "cpus $cpus, limit $memory: ready after $(( ($(date +%s%N) - start) / 1000000 )) ms"
memory_line() { docker exec $name sh -c 'grep -E "VmHWM|RssAnon|RssFile" /proc/1/status | tr -s "\t \n" " "; echo "| cgroup peak $(($(cat /sys/fs/cgroup/memory.peak) / 1048576)) MiB"'; }
echo "  idle: $(memory_line)"
for f in "$@" "$1"; do
  curl -sS -o /tmp/earmark-store/answer.json -w "  $(($(stat -c %s "$f") / 88200)) s of audio: HTTP %{http_code} in %{time_total} s\n" --data-binary @"$f" -H 'Content-Type: application/octet-stream' "http://127.0.0.1:8107/analyse?rate=44100"
done
echo "  after: $(memory_line)"
