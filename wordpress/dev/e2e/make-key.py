#!/usr/bin/env python3
"""Creates an account and a store API key on a dev server; writes the key to a private file.
usage: make-key.py <base-url> <server-log> <key-file>. Prints neither link nor key."""
import json
import os
import re
import sys
import time
import urllib.request

base, log, key_file = sys.argv[1:]


def post(path, body, token=None):
    headers = {"Content-Type": "application/json", **({"Authorization": "Bearer " + token} if token else {})}
    request = urllib.request.Request(base + path, json.dumps(body).encode(), headers)
    with urllib.request.urlopen(request, timeout=30) as r:
        content = r.read()
    return json.loads(content) if content else None


email = f"shop-{int(time.time())}@example.invalid"
post("/api/auth/request", {"email": email})
for _ in range(50):
    found = re.findall(re.escape(email) + r" : \S*/login#(\S+)", open(log).read())
    if found:
        break
    time.sleep(0.1)
session = post("/api/auth/verify", {"token": found[-1]})["session"]
key = post("/api/me/keys", {"name": "test shop", "scopes": ["store"]}, session)["key"]
with os.fdopen(os.open(key_file, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600), "w") as f:
    f.write(key)
