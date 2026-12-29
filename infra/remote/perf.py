#!/usr/bin/env python3
"""End-to-end timing on the server (infra/perf.sh): for each file, upload it to the embed route as
the website does (register -> embed -> marked file back), then read the original and the marked file
through /api/detect. Prints seconds and sizes per step. Uses the smoke-test account and smoke.py's
login; the token and session stay in this process."""
import importlib.util, sys, time, urllib.request
from pathlib import Path

spec = importlib.util.spec_from_file_location("smoke", "/root/earmark-smoke.py")
smoke = importlib.util.module_from_spec(spec)
spec.loader.exec_module(smoke)


def post_raw(path, raw, session=None):
    """POST raw bytes; returns (status, seconds, response bytes)."""
    headers = {"Content-Type": "application/octet-stream"}
    if session:
        headers["Authorization"] = "Bearer " + session
    req = urllib.request.Request(smoke.BASE + path, data=raw, method="POST", headers=headers)
    t = time.monotonic()
    try:
        with urllib.request.urlopen(req, timeout=600) as r:
            body = r.read()
            return r.status, time.monotonic() - t, body
    except urllib.error.HTTPError as e:
        return e.code, time.monotonic() - t, e.read()


def main(files):
    session = smoke.login()
    for f in map(Path, files):
        raw = f.read_bytes()
        _, w = smoke.call("POST", "/api/works", {"artist": "Smoke Test", "title": "Perf " + f.stem}, session)
        st, s, marked = post_raw(f"/api/works/{w['work-id']}/embed?format=flac&name={f.name}", raw, session)
        print(f"{f.name} ({len(raw) >> 20} MB): embed {st} in {s:.1f} s, {len(marked) >> 20} MB back")
        if st != 200:
            print("  ", marked[:200].decode(errors="replace"))
            continue
        st, s, res = post_raw("/api/detect", marked)
        print(f"  detect marked: {st} in {s:.1f} s")
        st, s, res = post_raw("/api/detect", raw)
        print(f"  detect original (unmarked): {st} in {s:.1f} s")


if __name__ == "__main__":
    main(sys.argv[1:])
