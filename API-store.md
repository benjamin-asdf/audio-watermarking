# API contract: licences, resolve, jobs, purchases

Contract between server, engine, website, desktop app and WordPress plugin for
[SPEC-store.md](SPEC-store.md). JSON keys are kebab-case. IDs of works and purchases are strings
(they exceed JS safe integers). Errors: `{"error": "..."}` with a 4xx/5xx status.

## Authentication

`Authorization: Bearer <token>`, where the token is a login session or an API key (`emk_` prefix).
Scopes of a key: `read` (GET on own data, video reports) and `store` (everything a session may do,
except managing keys). Key management accepts sessions only. "auth" below means session or key.

| Call | Body → result |
|---|---|
| `GET /api/me/keys` (session) | → `{"keys": [{"id","name","scopes","created-at","last-used-at"}]}` |
| `POST /api/me/keys` (session) | `{"name","scopes"}` → 201, the same entry plus `"key"`, shown only once |
| `DELETE /api/me/keys/:id` (session) | → 204 |

## Licences

```json
{"id": "creator", "version": 1, "name": "Creator", "kind": "preset", "reviewed": false,
 "fields": {"youtube": true, "monetization": true, "advertising": false,
            "credit": true, "credit-text": "Music: {artist} – {title}",
            "exclusive": false, "term-months": null},
 "document-type": "text", "document-sha256": "...",
 "document-url": "https://.../api/licences/creator/versions/1/document"}
```

`kind` is `preset` or `custom`; `term-months: null` means unlimited; `credit-text` is optional.
Preset ids are the slugs `free-credit`, `creator`, `commercial`, `exclusive`; custom ids are UUIDs.

| Call | Body → result |
|---|---|
| `GET /api/licences/presets` (public) | → `{"licences": [Licence]}` |
| `GET /api/me/licences` (auth) | → `{"licences": [Licence]}`, own custom ones, latest versions |
| `POST /api/me/licences` (auth) | `{"name","fields","document"}` → 201 Licence |
| `POST /api/me/licences/:id/versions` (auth) | same body → 201 Licence with the next version |
| `DELETE /api/me/licences/:id` (auth) | → 204; 409 if a work record or a purchase refers to it |
| `GET /api/licences/:id` (public) | → latest Licence |
| `GET /api/licences/:id/versions/:v` (public) | → Licence |
| `GET /api/licences/:id/versions/:v/document` (public) | → document as attachment |

`document` is `{"type": "text", "text": "..."}` or `{"type": "pdf", "base64": "..."}`, at most 5 MB
decoded; a PDF must start with `%PDF-`. An account may have 50 own licences, 100 MB of documents and
20 active API keys; beyond that the answer is 409.

The work record gets an optional `"licence": {"id", "version"}`. The server checks that it is a
preset or owned by the account and stores it with `document-sha256` added, so the timestamp covers
it. Public work views carry the full Licence under `"licence"` next to `"record"`. The old free-text
`license` field stays valid.

`licence` states the terms of the track for everybody. What a shop offers for sale goes into the record
as a list instead, also when it is a single licence: `"licences": [{"id", "version"}]`,
1 to 20, checked and completed with `document-sha256` like `licence`; a record has one of the two,
not both. Public work views and `resolve` matches then carry the full Licences under `"licences"`
(`[]` if there are none) and `"licence": null`. The list says what the track is offered under, not
what somebody bought: only a purchase ID answers that, and its match carries the bought `licence`.

## Resolve and video reports

| Call | Body → result |
|---|---|
| `POST /api/resolve` (public) | `{"urls": [...]}`, at most 100 → `{"results": [Entry]}`, in input order |
| `POST /api/videos/report` (auth) | `{"url","candidates","fingerprint"}` → Entry |

```json
{"url": "...", "video-id": "...", "status": "detected", "checked-at": "...",
 "matches": [{"earmark-id": "...", "work-id": "...", "artist": "...", "title": "...",
              "audio": "verified", "reported-by": "desktop-app", "revoked": false,
              "licence": {}}]}
```

- `status`: `detected`, `no-mark`, `unknown`, `invalid-url`. `matches` is empty unless `detected`.
- `earmark-id` is the purchase ID if the mark carries one, else equal to `work-id`.
- `audio`: `verified`, `audio-differs` or `id-found`, as in `/api/lookup`.
- `licence` is the full Licence or null. It is read when resolving; only IDs are stored per video.
- A later `no-mark` report never deletes a stored match.
- At most 20 matches are taken from a report and returned per video; the reporting accounts take turns.

## Marking jobs

Audio is uploaded as the raw request body, at most 300 MB. Marking takes tracks of up to 15 minutes
(server setting), proportionally less above 48 kHz or with more than two channels. Longer files can still be looked up: their first
15 minutes are read. Uploads slower than 25 KB/s end with 408.

| Call | Body → result |
|---|---|
| `POST /api/works/:id/jobs?name=&format=flac\|wav&preview=true\|false` (auth) | audio → 202 Job; marks with the work ID and finalizes the work |
| `POST /api/purchases/:id/jobs?name=&format=flac\|wav` (auth) | audio → 202 Job; marks with the purchase ID |
| `GET /api/jobs/:id` (auth, owner) | → Job |
| `GET /api/jobs/:id/files/marked`, `.../files/preview` (auth, owner) | → audio |
| `DELETE /api/jobs/:id` (auth, owner) | → 204, deletes the files |

```json
{"id": "...", "status": "queued", "error": null, "files": ["marked", "preview"],
 "duration": 183.2, "peaks": [0.1, 0.8]}
```

`status`: `queued`, `running`, `done`, `failed`. `files`, `duration` and `peaks` are filled when
done (`peaks` only with a preview). The input is deleted once the job ends, results on DELETE or
after 24 h. The queue survives a server restart.

A failed Job also has `"retry"` (true: temporary cause, submit again later) and `"limit"` (`"works"` if a
plan limit was reached while it waited, else null). Submitting answers 409 if the work is registered
already, the purchase is revoked or a job for this ID is open; 429 if the account has 5 jobs with files
on the server (finished ones count until they are deleted); 503 if the server is short of disk space.
A DELETE while the work is being registered changes nothing: the job finishes and its file stays.
 The existing `/embed` call keeps working.

## Purchases (optional)

| Call | Body → result |
|---|---|
| `POST /api/works/:id/purchases` (auth, owner of a final work) | `{"buyer-id","licence": {"id","version"}}` → 201 Purchase |
| `GET /api/me/purchases?work-id=` (auth) | → `{"purchases": [Purchase]}` |
| `POST /api/purchases/:id/revoke` (auth, owner) | → 200 Purchase |

```json
{"id": "...", "work-id": "...", "buyer-id": "...", "licence": {}, "revoked": false, "created-at": "..."}
```

`buyer-id` is opaque, 1 to 64 characters. The POST is idempotent per work and buyer-id: repeating it
with the same licence returns the existing purchase with 200, with another licence 409.
`/api/lookup` and `/api/detect` resolve a purchase ID to its work and add
`"purchase": {"id", "licence", "revoked"}`, never the buyer-id.

## Engine CLI

`wmark preview <input> <output.mp3>` writes a compressed preview in which the mark stays readable
and prints `{"output", "duration", "peaks"}`: 800 numbers from 0 to 1, normalised to the loudest.

## Analysis

| Call | Body → result |
|---|---|
| `POST /api/works/:id/analysis?name=` (auth, owner) | audio → 202 Job; allowed for pending and final works, changes neither work nor audio |
| `GET /api/tags` (public) | → `{"tags": {"genre": [...], "mood": [...], "instrument": [...]}}`, the vocabulary |

The Job has `files: []` and, when done, `"analysis"`:

```json
{"bpm": 100.0, "key": "D minor",
 "tags": [{"category": "genre", "tag": "electronic", "score": 0.81}]}
```

`bpm` and `key` are null when no clear value is found. `score` is from 0 to 1, best first within a
category, and only useful suggestions are returned. The result is stored with the work and also
returned by `GET /api/works/:id/analysis` (auth, owner; 404 if there is none). It is a suggestion
and never part of the public record.

## Plans

`GET /api/me/plan` (auth) → `{"plan": "free", "enforced": true, "works": {"used": 3, "limit": 10},
"purchase-ids": false}`

Calls beyond the plan answer 402 with `{"error": "...", "limit": "works"}` or
`"limit": "purchase-ids"`. A work counts once it is final. Nothing that exists stops working.
