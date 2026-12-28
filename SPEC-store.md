# Spec: licences, YouTube resolve, WordPress store

Based on: 47be65e, 2026-12-28. Status: draft, nothing built yet.
Extends [SPEC.md](SPEC.md).

## Goal

A small music producer installs a WordPress plugin, uploads tracks, picks a licence and a price, and
has a music store with a player. Licensing, marking and lookup live in the earmark core behind an
API; the plugin is a thin client.

## Decisions

| Topic | Decision | State |
|---|---|---|
| Shop | WooCommerce (payment, orders, tax, refunds) | decided |
| Licences | Core feature: presets plus producers' own uploads | decided |
| YouTube | Links map to earmark IDs and licences; the mapping is stored | decided |
| Source of the mapping | Desktop app reads the mark from the video's audio locally | decided |
| ID granularity | One ID per track, always; optionally one more per purchase, with a buyer ID from the plugin | decided |

## Core: licences

A licence is a preset (no owner) or custom (owned by an account). Versions are immutable: a change
creates a new version, and existing sales keep theirs.

| Field | Values |
|---|---|
| `youtube` | allowed / not allowed |
| `monetization` | allowed / not allowed |
| `advertising` | allowed / not allowed |
| `credit` | required (with credit text) / not required |
| `exclusive` | yes / no |
| `term` | unlimited / number of months |
| `document` | text or PDF, with SHA-256 |

- Presets (draft names): `free-credit`, `creator`, `commercial`, `exclusive`. Each carries
  `reviewed: false` until a lawyer has checked it; UI and API show that.
- Custom licences: the producer uploads a document and must fill in the same fields. The document
  prevails if they conflict. Label: "Custom licence, not reviewed by earmark".
- Documents are public to anyone who looks up a track; the upload form says so. PDFs are size
  limited and served as downloads, never inline.
- The work record references licence id, version and document hash, so the existing timestamps
  cover the licence too. Old records with a free-text `license` stay valid.

## Core: IDs per purchase (optional)

- Off by default; the producer switches it on for the store or for single tracks. Off: every buyer
  gets the same file, marked with the track ID, and no marking job runs per purchase.
- On: each purchase gets its own payload, pointing to the work, the licence version and a buyer ID
  the plugin supplies. The buyer's copy is marked from the unmarked master.
- The buyer ID is an opaque string (at most 64 characters) that only the shop can map to a person.
  It is stored in the registry, not in the audio: the audio carries only the earmark ID.
- Work IDs and purchase IDs share one ID space. Lookup resolves a purchase ID to its work and licence.
- Public lookup shows track and licence. The buyer ID is visible to the producer only;
  earmark never receives the buyer's name or email.
- A refund revokes the purchase ID; lookup then reports the licence as revoked. Without purchase IDs
  a refund is visible only in the shop.

## Core: resolve

`POST /api/resolve` takes a list of YouTube links (watch, youtu.be, shorts, embed; reduced to the
video ID) and returns one entry per link, in order:

```json
{"url": "...", "video-id": "...", "status": "detected",
 "matches": [{"earmark-id": "...", "artist": "...", "title": "...", "reported-by": "desktop-app",
              "licence": {"id": "...", "version": 1, "kind": "preset", "reviewed": false,
                          "fields": {}, "document-url": "..."}}]}
```

- Status: `detected` (reported by the desktop app), `unknown` (not checked yet),
  `no-mark` (checked, nothing found), `invalid-url`. Neither `unknown` nor `no-mark` means free to use.
- The server itself never fetches from YouTube; it answers from stored results.
- A video can contain several tracks, hence `matches`.

## Desktop app: YouTube check

1. The user pastes a list of links. The app asks `resolve` first and skips links already `detected`.
2. For the rest it fetches the audio on the user's machine, one at a time, into a temp file.
3. The bundled engine reads the mark; the audio is deleted right after. Audio never reaches earmark.
4. The app sends video ID, payload candidates and fingerprint to `POST /api/videos/report`
   (signed in). The server validates the payload tag, stores the result and returns ID and licence.
5. Result list: track, licence, status per link; failures are shown per link; export as CSV.

- Fetching uses a `yt-dlp` the user installed themselves; the app does not bundle it. YouTube's
  terms forbid downloads without permission, and the app says so before the first use.
- Request the M4A/AAC audio: the engine reads M4A today, Opus input is untested. In the engine's
  benchmark AAC at 128 and 64 kbit/s kept the mark in all tracks; a real YouTube upload is untested.
- A report is a claim by the reporting account: a valid payload proves the ID exists, not that it
  was in that video. Results carry who reported them and when, and can be re-checked.

## Core: API access and jobs

- API keys: created and revoked on the website, scoped, stored as hashes only.
- Marking becomes a queued job (today: one at a time, others get HTTP 429). Submit, poll, fetch.
- The queue holds audio on disk until the job is done and fetched, at most 24 h. This changes
  today's "never stored" behaviour, so the privacy text has to change with it.
- Previews need a compressed format; the engine writes only FLAC and WAV today.

## WordPress plugin

PHP, GPL-2.0-or-later, talks to earmark over HTTPS only.

- Setup: paste the API key, pick default licences and prices.
- Track: upload the master, choose licences. Each licence is a variation of one WooCommerce product
  with its own price. The master is stored outside the public web path.
- Player: block and shortcode with waveform, playlist, licence summary and buy button. It serves
  the marked preview only.
- Purchase: a paid order gives the buyer the marked file and the licence document. With purchase IDs
  on, a background job first requests the ID and the buyer's own copy, passing a random buyer ID the
  plugin keeps with the order; retries and a visible error state for the producer.
- Exclusive: can be sold once; afterwards the track leaves the store. Earlier non-exclusive sales
  stay valid.

## Milestones

1. Licences (presets, custom uploads, versions) and API keys.
2. `resolve` and video reports; YouTube check in the desktop app.
3. Job queue, purchase IDs, compressed previews.
4. Plugin: tracks, player, WooCommerce purchase.
5. End-to-end test: install, upload, buy in WooCommerce test mode, look up the bought file.

## Open

- Lawyer review of the presets before they are offered as reviewed.
- Pricing: do IDs per purchase cost the producer anything?

## Ideas (not planned)

- Declared YouTube links: producers enter links for their own tracks, buyers on the order page for
  their purchase. Would cover old, unmarked songs. A declaration is a claim, not proof, and would
  need its own status in `resolve`.
