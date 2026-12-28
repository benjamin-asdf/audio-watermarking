"""HTTP interface of the tagging service. Stateless: samples in, suggestions out, nothing on disk.

POST /analyse?rate=44100   body: mono samples, signed 16-bit little-endian, at most 10 minutes
  200 {"bpm": 100.0 | null, "key": "D minor" | null, "tags": [{"category", "tag", "score"}]}
  400/411/413 request not understood, 422 {"error"} nothing to analyse, 503 busy
GET /health                200 {"status": "ok"}

Another implementation (say, on a GPU provider) only has to answer /analyse the same way.
Environment: TAGGER_HOST (127.0.0.1), TAGGER_PORT (8107), TAGGER_THREADS (2).
"""
import ctypes
import json
import os
import signal
import sys
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlsplit

THREADS = os.environ.get("TAGGER_THREADS", "2")
# Before numpy and torch load: their thread pools would otherwise take every core.
for name in ("OMP_NUM_THREADS", "OPENBLAS_NUM_THREADS", "MKL_NUM_THREADS"):
    os.environ[name] = THREADS

import numpy as np  # noqa: E402

RATE = 44100
MAX_SECONDS = 600
MAX_BYTES = 2 * RATE * MAX_SECONDS
MIN_SECONDS = 1
SOCKET_TIMEOUT_SECONDS = 30
QUEUE_TIMEOUT_SECONDS = 120


class Refused(Exception):
    def __init__(self, status, message):
        super().__init__(message)
        self.status, self.message = status, message


class Analyser:
    def __init__(self):
        import torch
        from suggest import Suggester
        from tempo_key import tempo_and_key
        torch.set_num_threads(int(THREADS))
        self.suggester, self.tempo_and_key = Suggester(), tempo_and_key

    def analyse(self, samples):
        wave = np.frombuffer(samples, dtype="<i2").astype(np.float32) / 32768
        return {**self.tempo_and_key(wave), "tags": self.suggester.suggestions(wave, RATE)}


def return_memory():
    """glibc keeps freed memory; on a small box the server next door needs it."""
    try:
        ctypes.CDLL("libc.so.6").malloc_trim(0)
    except OSError:
        pass


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    server_version, sys_version = "tagger", ""
    timeout = SOCKET_TIMEOUT_SECONDS
    analyser = None
    one_at_a_time = threading.Lock()

    def answer(self, status, body):
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        if status != 200:  # the body may still be unread
            self.send_header("Connection", "close")
            self.close_connection = True
        self.end_headers()
        self.wfile.write(data)

    def body_length(self):
        url = urlsplit(self.path)
        if url.path != "/analyse":
            raise Refused(404, "not found")
        if parse_qs(url.query).get("rate") != [str(RATE)]:
            raise Refused(400, f"rate must be {RATE}")
        length = self.headers.get("Content-Length", "")
        if not (length.isascii() and length.isdigit()):
            raise Refused(411, "Content-Length is required")
        if int(length) > MAX_BYTES:
            raise Refused(413, f"at most {MAX_SECONDS} seconds")
        if int(length) % 2:
            raise Refused(400, "16-bit samples expected")
        if int(length) < 2 * RATE * MIN_SECONDS:
            raise Refused(422, "the track is shorter than a second")
        return int(length)

    def discard_body(self):
        """Closing with unread data resets the connection, and the client may never see the answer."""
        length = self.headers.get("Content-Length", "")
        left = min(int(length), MAX_BYTES) if length.isascii() and length.isdigit() else 0
        while left > 0 and (chunk := self.rfile.read(min(left, 1 << 16))):
            left -= len(chunk)

    def do_GET(self):
        self.answer(*((200, {"status": "ok"}) if self.path == "/health" else (404, {"error": "not found"})))

    def do_POST(self):
        start, unread = time.perf_counter(), True
        try:
            length = self.body_length()
            # The body is read under the lock, so waiting requests cost no memory.
            if not self.one_at_a_time.acquire(timeout=QUEUE_TIMEOUT_SECONDS):
                raise Refused(503, "busy")
            try:
                unread = False
                samples = self.rfile.read(length)
                if len(samples) != length:
                    raise Refused(400, "the upload was cut off")
                result = self.analyser.analyse(samples)
            finally:
                samples = None
                self.one_at_a_time.release()
                return_memory()
            self.answer(200, result)
            print(f"analysed {length / 2 / RATE:.0f} s of audio in {time.perf_counter() - start:.1f} s", flush=True)
        except Refused as e:
            try:
                if unread and e.status != 413:
                    self.discard_body()
                self.answer(e.status, {"error": e.message})
            except (TimeoutError, ConnectionError):
                self.close_connection = True
        except (TimeoutError, ConnectionError):
            self.close_connection = True
        except Exception as e:  # the next request may be fine
            print("analysis failed:", type(e).__name__, e, file=sys.stderr, flush=True)
            self.answer(500, {"error": "internal error"})

    def log_message(self, *args):
        pass


def main():
    host, port = os.environ.get("TAGGER_HOST", "127.0.0.1"), int(os.environ.get("TAGGER_PORT", "8107"))
    Handler.analyser = Analyser()
    return_memory()  # the random weights the model was created with
    server = ThreadingHTTPServer((host, port), Handler)
    server.daemon_threads = True
    signal.signal(signal.SIGTERM, lambda *_: threading.Thread(target=server.shutdown).start())
    print(f"listening on {host}:{port}", flush=True)
    server.serve_forever()


if __name__ == "__main__":
    main()
