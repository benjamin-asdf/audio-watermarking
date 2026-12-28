#!/usr/bin/env python3
"""End-to-end check of the store API against a running dev server with the real engine.

usage: store.py <base-url> <server-log> <track.wav>

Signs in through the login link in the dev server's log, then: API key, custom licence, marking
job with preview, purchase copy, lookup of clips, video report, resolve, revoke. Needs ffmpeg.
Never prints tokens or keys.
"""
import json
import re
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path

BASE, LOG, TRACK = sys.argv[1].rstrip("/"), Path(sys.argv[2]), Path(sys.argv[3])
VIDEO = "https://youtu.be/AAAAAAAAAAA"
JOB_DEADLINE_SECONDS = 180


def call(method, path, body=None, token=None, raw=False):
    """-> (status, parsed JSON or bytes)"""
    data, headers = None, {}
    if isinstance(body, bytes):
        data, headers["Content-Type"] = body, "application/octet-stream"
    elif body is not None:
        data, headers["Content-Type"] = json.dumps(body).encode(), "application/json"
    if token:
        headers["Authorization"] = "Bearer " + token
    request = urllib.request.Request(BASE + path, data=data, method=method, headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=120) as r:
            status, content = r.status, r.read()
    except urllib.error.HTTPError as e:
        status, content = e.code, e.read()
    if raw:
        return status, content
    return status, json.loads(content) if content else None


def check(name, ok, detail=""):
    print(("ok    " if ok else "FAIL  ") + name, detail if not ok else "")
    if not ok:
        sys.exit(1)


def sign_in():
    email = f"e2e-{int(time.time())}@example.invalid"
    call("POST", "/api/auth/request", {"email": email})
    for _ in range(50):
        links = re.findall(re.escape(email) + r" : \S*/login#(\S+)", LOG.read_text())
        if links:
            return call("POST", "/api/auth/verify", {"token": links[-1]})[1]["session"]
        time.sleep(0.1)
    sys.exit("no login link in the server log")


def finished_job(job, token):
    deadline = time.time() + JOB_DEADLINE_SECONDS
    while time.time() < deadline:
        _, state = call("GET", f"/api/jobs/{job['id']}", token=token)
        if state["status"] in ("done", "failed"):
            return state
        time.sleep(0.5)
    sys.exit("job did not finish in time")


def clip(audio, suffix, directory):
    """20 s out of the middle as 128 kbit/s MP3, like something found in the wild."""
    source, out = Path(directory) / f"in{suffix}", Path(directory) / "clip.mp3"
    source.write_bytes(audio)
    subprocess.run(["ffmpeg", "-v", "error", "-y", "-ss", "20", "-t", "20", "-i", source, "-b:a", "128k", out], check=True)
    return out.read_bytes()


def main():
    session = sign_in()
    status, key = call("POST", "/api/me/keys", {"name": "e2e", "scopes": ["store"]}, session)
    check("API key created", status == 201, status)
    token = key["key"]

    fields = {"youtube": True, "monetization": True, "advertising": False, "credit": True,
              "exclusive": False, "term-months": 12}
    status, licence = call("POST", "/api/me/licences", {
        "name": "E2E licence", "fields": fields,
        "document": {"type": "text", "text": "Test licence"}}, token)
    check("custom licence uploaded", status == 201 and licence["kind"] == "custom", status)
    ref = {"id": licence["id"], "version": 1}

    status, work = call("POST", "/api/works", {"artist": "E2E", "title": "Track", "licence": ref}, token)
    check("work created with the licence", status == 201, status)
    work_id = work["work-id"]

    master = TRACK.read_bytes()
    status, job = call("POST", f"/api/works/{work_id}/jobs?name=track.wav&format=flac&preview=true", master, token)
    check("marking job accepted", status == 202, status)
    state = finished_job(job, token)
    check("marking job done", state["status"] == "done", state.get("error"))
    check("preview has 800 peaks", len(state["peaks"]) == 800 and max(state["peaks"]) == 1, len(state["peaks"] or []))
    _, marked = call("GET", f"/api/jobs/{job['id']}/files/marked", token=token, raw=True)
    _, preview = call("GET", f"/api/jobs/{job['id']}/files/preview", token=token, raw=True)
    check("files deleted on request", call("DELETE", f"/api/jobs/{job['id']}", token=token)[0] == 204
          and call("GET", f"/api/jobs/{job['id']}", token=token)[0] == 404)

    with tempfile.TemporaryDirectory() as directory:
        for name, audio, suffix in (("marked file", marked, ".flac"), ("preview", preview, ".mp3")):
            _, found = call("POST", "/api/detect", clip(audio, suffix, directory))
            check(f"clip of the {name} leads to the track and its licence",
                  found["status"] == "verified" and found["work"]["work-id"] == work_id
                  and found["work"]["licence"]["id"] == ref["id"] and "purchase" not in found, found["status"])

        order = {"buyer-id": "e2e-buyer", "licence": {"id": "commercial", "version": 1}}
        status, purchase = call("POST", f"/api/works/{work_id}/purchases", order, token)
        check("purchase created", status == 201, status)
        check("same purchase again returns the same ID",
              call("POST", f"/api/works/{work_id}/purchases", order, token)[1]["id"] == purchase["id"])
        _, job = call("POST", f"/api/purchases/{purchase['id']}/jobs?name=track.wav&format=flac", master, token)
        state = finished_job(job, token)
        check("purchase copy marked", state["status"] == "done", state.get("error"))
        _, copy = call("GET", f"/api/jobs/{job['id']}/files/marked", token=token, raw=True)
        call("DELETE", f"/api/jobs/{job['id']}", token=token)
        found_clip = clip(copy, ".flac", directory)
        _, found = call("POST", "/api/detect", found_clip)
        check("clip of the purchase copy leads to the purchase",
              found["status"] == "verified" and found["purchase"]["id"] == purchase["id"]
              and found["purchase"]["licence"]["id"] == "commercial")
        check("buyer-id stays private", "e2e-buyer" not in json.dumps(found))

        clip_path = Path(directory) / "clip.mp3"
        engine = sys.argv[4] if len(sys.argv) > 4 else "wmark"
        local = json.loads(subprocess.run([engine, "detect", clip_path], check=True, capture_output=True).stdout)

    report = {"url": VIDEO, "candidates": [c["payload"] for c in local["candidates"]], "fingerprint": local["fingerprint"]}
    status, entry = call("POST", "/api/videos/report", report, token)
    check("video report stored", status == 200 and entry["status"] == "detected", status)

    def match():
        _, answer = call("POST", "/api/resolve", {"urls": [VIDEO + "?t=5", "https://example.com/x"]})
        check("resolve keeps order and flags foreign links", answer["results"][1]["status"] == "invalid-url")
        return next(m for m in answer["results"][0]["matches"] if m["earmark-id"] == purchase["id"])

    found = match()
    check("resolve returns the purchased licence", found["work-id"] == work_id
          and found["licence"]["id"] == "commercial" and not found["revoked"])
    call("POST", f"/api/purchases/{purchase['id']}/revoke", token=token)
    check("revoked purchase shows as revoked", match()["revoked"])
    call("DELETE", f"/api/me/keys/{key['id']}", token=session)
    check("revoked key is refused", call("GET", "/api/me/works", token=token)[0] == 401)


if __name__ == "__main__":
    main()
