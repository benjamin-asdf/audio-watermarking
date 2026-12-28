"""python -m unittest test_service   (needs models/, see README.md)"""
import http.client
import json
import sys
import threading
import unittest
from http.server import ThreadingHTTPServer
from pathlib import Path

import service  # first: sets the thread limits
import numpy as np

sys.path.insert(0, str(Path(__file__).parent / "eval"))
import synth
from clap_audio import windows
from vocabulary import VOCABULARY


def pcm(wave):
    return (np.clip(wave, -1, 1) * 32767).astype("<i2").tobytes()


class ServiceTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        service.Handler.analyser = service.Analyser()
        cls.server = ThreadingHTTPServer(("127.0.0.1", 0), service.Handler)
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.server.server_close()

    def request(self, method, path, body=None, headers=None):
        c = http.client.HTTPConnection(*self.server.server_address, timeout=60)
        try:
            c.request(method, path, body, headers or {})
            r = c.getresponse()
            return r.status, json.loads(r.read())
        finally:
            c.close()

    def without_length(self, path):
        c = http.client.HTTPConnection(*self.server.server_address, timeout=60)
        c.putrequest("POST", path)
        c.endheaders()
        status = c.getresponse().status
        c.close()
        return status

    def analyse(self, wave):
        return self.request("POST", "/analyse?rate=44100", pcm(wave))

    def test_tempo_key_and_tags(self):
        status, r = self.analyse(synth.track("four-on-floor", 124, root=9, minor=True))
        self.assertEqual((200, 124.0, "A minor"), (status, r["bpm"], r["key"]))
        for category in VOCABULARY:
            part = [t for t in r["tags"] if t["category"] == category]
            self.assertTrue(all(t["tag"] in VOCABULARY[category] and 0 <= t["score"] <= 1 for t in part))
            self.assertEqual(sorted((t["score"] for t in part), reverse=True), [t["score"] for t in part])

    def test_no_guess(self):
        self.assertEqual((200, {"bpm": None, "key": None, "tags": []}), self.analyse(np.zeros(20 * 44100)))
        self.assertIsNone(self.analyse(synth.beatless("wind"))[1]["bpm"])

    def test_short_track(self):
        status, r = self.analyse(synth.track("rock", 120, seconds=3))
        self.assertEqual((200, None), (status, r["bpm"]))

    def test_bad_requests(self):
        ok = "/analyse?rate=44100"
        self.assertEqual(200, self.request("GET", "/health")[0])
        self.assertEqual(404, self.request("GET", "/etc/passwd")[0])
        self.assertEqual(404, self.request("POST", "/other", b"x")[0])
        self.assertEqual(400, self.request("POST", "/analyse?rate=8000", b"xx")[0])
        for _ in range(20):
            self.assertEqual(400, self.request("POST", ok, b"x" * 5_000_001)[0])
        self.assertEqual(422, self.request("POST", ok, b"xx")[0])
        self.assertEqual(413, self.request("POST", ok, b"", {"Content-Length": str(service.MAX_BYTES + 2)})[0])
        self.assertEqual(411, self.without_length(ok))

    def test_windows_cover_the_track(self):
        ramp = np.arange(1, 1001, dtype=np.float32)
        starts = [w[0] for w in windows(ramp, 10, 5)]
        self.assertEqual([51, 251, 451, 651, 851], starts)
        self.assertEqual(100, len(windows(ramp[:30], 10, 5)[0]))

    def test_server_has_the_same_vocabulary(self):
        path = Path(__file__).parent.parent / "server/resources/tags.json"
        self.assertEqual({c: list(t) for c, t in VOCABULARY.items()}, json.loads(path.read_text()))


if __name__ == "__main__":
    unittest.main()
