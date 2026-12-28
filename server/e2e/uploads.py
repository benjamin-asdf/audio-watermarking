#!/usr/bin/env python3
"""Load test of the upload routes against a running dev server with the real engine.

usage: uploads.py <base-url> <server-log> <track.wav> <WM_JOBS_DIR> <java.io.tmpdir of the server>

Start the server with production's heap (-J-Xmx512m). For the marking queue, /detect and /embed: 6
uploads of 200 MB at once while other requests must keep answering. Then: uploads without a login are
refused before the body is sent, and aborted uploads leave no files. Never prints tokens.
"""
import http.client
import json
import re
import sys
import tempfile
import threading
import time
import urllib.parse
import wave
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

BASE, LOG, TRACK, JOBS, TMP = urllib.parse.urlparse(sys.argv[1]), *map(Path, sys.argv[2:6])
UPLOAD_BYTES = 200 * 1000 * 1000
PARALLEL = 6
SLOWEST_OK_SECONDS = 3
failures = 0


def check(name, ok, detail=""):
    global failures
    failures += not ok
    print(("ok    " if ok else "FAIL  ") + name, detail, flush=True)


def request(method, path, body=None, token=None, timeout=900):
    """-> (status, parsed JSON or None). body: a dict (JSON) or a Path (streamed from disk)."""
    connection = http.client.HTTPConnection(BASE.hostname, BASE.port, timeout=timeout)
    headers = {"Authorization": "Bearer " + token} if token else {}
    try:
        if isinstance(body, Path):
            headers |= {"Content-Type": "audio/wav", "Content-Length": str(body.stat().st_size)}
            with body.open("rb") as f:
                try:
                    connection.request(method, BASE.path + path, f, headers)
                except (BrokenPipeError, ConnectionResetError):
                    pass  ## refused while sending; the answer may still be readable
        else:
            headers["Content-Type"] = "application/json"
            connection.request(method, BASE.path + path, json.dumps(body) if body is not None else None, headers)
        r = connection.getresponse()
        content = r.read()
        is_json = "json" in (r.getheader("Content-Type") or "")
        return r.status, json.loads(content) if is_json and content else None
    finally:
        connection.close()


def sign_in(name):
    email = f"{name}-{time.time_ns()}@example.invalid"
    request("POST", "/api/auth/request", {"email": email})
    for _ in range(50):
        links = re.findall(re.escape(email) + r" : \S*/login#(\S+)", LOG.read_text())
        if links:
            return request("POST", "/api/auth/verify", {"token": links[-1]})[1]["session"]
        time.sleep(0.1)
    sys.exit("no login link in the server log")


def long_track(path):
    """The track repeated until the file has UPLOAD_BYTES."""
    with wave.open(str(TRACK)) as source, wave.open(str(path), "wb") as out:
        out.setparams(source.getparams())
        frames = source.readframes(source.getnframes())
        for _ in range(UPLOAD_BYTES // len(frames)):
            out.writeframesraw(frames)
        out.writeframesraw(frames[:UPLOAD_BYTES % len(frames) // 4 * 4])


class Prober:
    """Asks for the app shell and for a database answer all the time and keeps the slowest answer."""

    def __enter__(self):
        self.stop, self.slowest, self.bad, self.count = threading.Event(), 0.0, [], 0
        self.thread = threading.Thread(target=self.run)
        self.thread.start()
        return self

    def run(self):
        while not self.stop.wait(0.05):
            for args in (("GET", "/"), ("POST", "/api/resolve", {"urls": ["https://youtu.be/AAAAAAAAAAA"]})):
                started = time.monotonic()
                try:
                    status = request(*args, timeout=30)[0]
                except Exception as e:
                    status = type(e).__name__
                self.count += 1
                self.slowest = max(self.slowest, time.monotonic() - started)
                if status != 200:
                    self.bad.append(status)

    def __exit__(self, *_):
        self.stop.set()
        self.thread.join()


def in_parallel(name, calls, expected):
    def safely(call):
        try:
            return call()
        except Exception as e:
            return type(e).__name__, None
    started = time.monotonic()
    with Prober() as probe, ThreadPoolExecutor(len(calls)) as pool:
        answers = list(pool.map(safely, calls))
    statuses = [a[0] for a in answers]
    check(f"{len(calls)} parallel uploads to {name}", expected(statuses),
          f"{statuses} in {time.monotonic() - started:.1f} s")
    check("  other requests kept answering", probe.count > 0 and not probe.bad and probe.slowest < SLOWEST_OK_SECONDS,
          f"{probe.count} requests, slowest {probe.slowest * 1000:.0f} ms, errors {probe.bad[:5]}")
    return answers


def new_work(token):
    return request("POST", "/api/works", {"artist": "Load", "title": "Test"}, token)[1]["work-id"]


def files_left():
    return [f.name for d in (JOBS, TMP) for f in d.rglob("*") if f.is_file() and not f.name.startswith("hsperf")]


def wait_until(condition, seconds):
    deadline = time.monotonic() + seconds
    while time.monotonic() < deadline:
        if condition():
            return True
        time.sleep(0.25)
    return False


def start_upload(path, token, chunked=False):
    """Connection with the headers of a large upload sent and nothing else."""
    c = http.client.HTTPConnection(BASE.hostname, BASE.port, timeout=10)
    c.putrequest("POST", BASE.path + path)
    c.putheader("Content-Type", "audio/wav")
    c.putheader(*(("Transfer-Encoding", "chunked") if chunked else ("Content-Length", str(UPLOAD_BYTES))))
    if token:
        c.putheader("Authorization", "Bearer " + token)
    c.endheaders()
    return c


def main():
    tokens = [sign_in("load-a"), sign_in("load-b")]
    with tempfile.TemporaryDirectory(dir=Path.home() / ".cache") as directory:
        track = Path(directory) / "long.wav"
        long_track(track)

        uploads = [(tokens[i % 2], new_work(tokens[i % 2])) for i in range(PARALLEL)]
        jobs = in_parallel("/api/works/:id/jobs",
                           [lambda t=t, w=w: request("POST", f"/api/works/{w}/jobs?name=x.wav", track, t) for t, w in uploads],
                           lambda s: s == [202] * PARALLEL)
        ids = [(t, job["id"]) for (t, _), (status, job) in zip(uploads, jobs) if status == 202]
        states = lambda: [request("GET", f"/api/jobs/{i}", token=t)[1]["status"] for t, i in ids]
        wait_until(lambda: set(states()) <= {"done", "failed"}, 900)
        check("  all jobs marked", bool(ids) and set(states()) == {"done"}, states())
        for t, i in ids:
            request("DELETE", f"/api/jobs/{i}", token=t)

        in_parallel("/api/detect", [lambda: request("POST", "/api/detect", track)] * PARALLEL,
                    lambda s: s == [200] * PARALLEL)
        uploads = [(tokens[0], new_work(tokens[0])) for _ in range(PARALLEL)]
        in_parallel("/api/works/:id/embed (marks one at a time, refuses the others)",
                    [lambda t=t, w=w: request("POST", f"/api/works/{w}/embed?name=x.wav", track, t) for t, w in uploads],
                    lambda s: 200 in s and set(s) <= {200, 429})
    check("no files left", wait_until(lambda: not files_left(), 10), files_left())

    work = new_work(tokens[0])
    routes = [f"/api/works/{work}/jobs", f"/api/works/{work}/embed", "/api/purchases/1/jobs"]
    for path in routes:
        started = time.monotonic()
        c = start_upload(path, None)
        status = c.getresponse().status
        check(f"no login: {path.replace(work, ':id')} refused before the body", status == 401 and time.monotonic() - started < 2,
              f"{status} after {(time.monotonic() - started) * 1000:.0f} ms")
        c.close()

    for path, token in ((routes[0], tokens[0]), (routes[1], tokens[0]), ("/api/detect", None)):
        c = start_upload(path, token)
        for _ in range(50):
            c.send(b"\0" * 1000 * 1000)
        arrived = wait_until(files_left, 10)
        c.close()
        check(f"aborted upload to {path.replace(work, ':id')} is cleaned up",
              arrived and wait_until(lambda: not files_left(), 10), files_left())
    c = start_upload(routes[0], tokens[0], chunked=True)
    c.send(b"5\r\naudio\r\n0\r\n\r\n")
    status = c.getresponse().status
    check("an aborted upload does not block the work, and uploads without a length work", status == 202, status)
    sys.exit(1 if failures else 0)


main()
