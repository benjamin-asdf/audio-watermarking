#!/usr/bin/env python3
"""End-to-end check of tag suggestions against a running dev server, the real engine and the real
tagging service.

usage: analysis.py <base-url> <server-log> <track> [<track> ...]   (add --down when the service is off)
Never prints tokens.
"""
import json
import sys
from pathlib import Path

down = "--down" in sys.argv
if down:
    sys.argv.remove("--down")
sys.path.insert(0, str(Path(__file__).parent))
TRACKS = [Path(p) for p in sys.argv[3:]]
from store import call, check, finished_job, sign_in  # noqa: E402  (reads sys.argv)

session = sign_in()
status, vocabulary = call("GET", "/api/tags")
check("vocabulary is public", status == 200 and set(vocabulary["tags"]) == {"genre", "mood", "instrument"}, status)
for track in TRACKS:
    _, work = call("POST", "/api/works", {"artist": "E2E", "title": track.stem}, session)
    uri = f"/api/works/{work['work-id']}"
    status, job = call("POST", f"{uri}/analysis?name={track.name}", track.read_bytes(), session)
    check(f"{track.name}: accepted", status == 202 and job["files"] == [], status)
    state = finished_job(job, session)
    if down:
        check("fails with a clear reason: " + str(state["error"]), state["status"] == "failed" and "analysis" not in state)
    else:
        check("done", state["status"] == "done", state.get("error"))
        result = state["analysis"]
        check("stored with the work", call("GET", f"{uri}/analysis", token=session) == (200, result))
        check("not public", call("GET", uri)[0] == 404 and call("GET", f"{uri}/analysis")[0] == 401)
        check("only known tags", all(t["tag"] in vocabulary["tags"][t["category"]] for t in result["tags"]))
        print("     ", json.dumps(result))
    status, marking = call("POST", f"{uri}/jobs?name={track.name}&format=flac", track.read_bytes(), session)
    state = finished_job(marking, session)
    check("marking works as before", state["status"] == "done", state.get("error"))
    if not down:
        check("the public record says nothing about it", "analysis" not in json.dumps(call("GET", uri)[1]))
    for j in (job, marking):
        call("DELETE", f"/api/jobs/{j['id']}", token=session)
