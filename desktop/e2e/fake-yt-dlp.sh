#!/usr/bin/env bash
## Stand-in for yt-dlp in the tests: no network. Link it as `yt-dlp` into a directory that holds
## marked.m4a and plain.m4a. The video ID picks the behaviour; every call is logged to calls.log
## next to it (one line per call: the arguments, tab separated).
set -u
here="$(cd "$(dirname "$0")" && pwd)"
if [ "${*: -1}" = "--version" ]; then echo "2026.12.12"; exit 0; fi
(IFS=$'\t'; echo "$*" >>"$here/calls.log")

fail() { echo "ERROR: $1" >&2; exit 1; }
progress() { echo "earmark-progress $1 100"; }

## The contract with the app: separator before the URL, no user config, no playlists.
[ "${*: -2:1}" = "--" ] || fail "no -- before the URL"
[[ " $* " == *" --ignore-config "* && " $* " == *" --no-playlist "* ]] || fail "missing safety options"
[[ " $* " != *cookies* ]] || fail "cookies were passed"
url="${*: -1}"
id="${url#https://www.youtube.com/watch?v=}"
[ "${#id}" = 11 ] || fail "unexpected URL"

case "$id" in
  okMarked*|-okMarked*) progress 50; sleep 0.3; cp "$here/marked.m4a" audio.m4a; progress 100 ;;
  noMark*) cp "$here/plain.m4a" audio.m4a ;;
  damaged*) head -c 20000 /dev/urandom >audio.m4a ;;
  refused*)
    echo "WARNING: [youtube] something harmless" >&2
    fail "[youtube] $id: Sign in to confirm you’re not a bot. Use --cookies-from-browser or --cookies for the authentication. See  https://example.invalid" ;;
  noM4a*) fail "[youtube] $id: Requested format is not available. Use --list-formats for a list of available formats" ;;
  ## Refuses the first time, works the second time.
  flaky*)
    if [ -e "$here/$id.seen" ]; then cp "$here/marked.m4a" audio.m4a
    else touch "$here/$id.seen"; fail "[youtube] $id: Video unavailable"; fi ;;
  ## Hangs with a child process, like the standalone yt-dlp; the child's pid goes to <id>.pid.
  slow*)
    head -c 1000 /dev/zero >audio.m4a; progress 10
    sleep 60 &
    echo "$!" >"$here/$id.pid"
    wait ;;
  ## Ignores --max-filesize and keeps writing (100 MB, then hangs).
  tooBig*) head -c 100000000 /dev/zero >audio.m4a; sleep 60 ;;
  ## Same, but finished before anyone looks.
  quickBig*) head -c 100000000 /dev/zero >audio.m4a ;;
  maxSize*) echo "[download] File is larger than max-filesize (99999999 bytes > 83886080 bytes). Aborting." ;;
  live*) echo "[download] Some title does not pass filter (!is_live), skipping .." ;;
  adult*) echo "[download] Skipping \"Some title\" because it is age restricted" ;;
  empty*) ;;
  *) fail "[youtube] $id: Video unavailable" ;;
esac
