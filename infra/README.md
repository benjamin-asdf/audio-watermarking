# Infra

Earmark runs like summerfest: a Clojure process under systemd on the Hetzner box. Since 2026-12-29 it
is reached directly at https://earmark.benjamin-schwerdtner.de (DNS at Hetzner, Let's Encrypt on the
box). The old address https://benjamin-schwerdtner.de/earmark still goes through the linode.

```
browser / desktop app / plugin                   old clients (desktop 0.1.0–0.1.2, early plugin installs)
  │ https://earmark.benjamin-schwerdtner.de/…      │ https://benjamin-schwerdtner.de/earmark/…
  │                                                ▼
  │                                   linode (nginx, TLS)   config: ~/repos/faster-than-light-memes/build/nginx/nginx.conf
  │                                                │ https, pinned self-signed cert (location ^~ /earmark)
  ▼                                                ▼
Hetzner 49.12.218.29 / 2a01:4f8:c015:26d8::1 (project "partymaker", cx23, fsn1, Ubuntu 24.04; ufw: 80, 443)
  nginx ─ sites-enabled/earmark       :443 earmark.benjamin-schwerdtner.de (Let's Encrypt, certbot.timer)
        ─ sites-enabled/earmark-http  :80  ACME challenges, otherwise → https
        ─ sites-enabled/summerfest    :443 catch-all, linode only (snippets/linode-only.conf); includes
                                       snippets/earmark-origin.conf: /earmark/api/ passed through without
                                       the prefix, other /earmark pages → 301 to the subdomain
  │ http
  ▼
  earmark.service  127.0.0.1:8097, user earmark, -Xmx512m
    ├─ Postgres 16 (shared cluster, db + role `earmark`)
    └─ subprocesses: /opt/earmark/bin/wmark (self-contained: own engine, decoding, fingerprint); ots (venv)
```

The app runs at the root path (`WM_BASE_PATH` empty). It can still be mounted under a prefix: the
server then strips it and writes it into the page's `<base href>`.

## Files

| File | What |
|---|---|
| `deploy.env` | Targets (host, root, port, base path, public URL). No secrets. Local override: `deploy.local.env` (gitignored) |
| `bootstrap.sh` → `remote/bootstrap-origin.sh` | One-time, idempotent server setup (see below) |
| `deploy.sh` | Build UI + `wmark`, rsync, restart, wait for health (deadline 120 s) |
| `build-wmark.sh` | Builds `wmark` in `rust:1-bookworm` plus cmake (`wmark-build.Dockerfile`, for libFLAC; needs glibc ≤ 2.36, the server has 2.39) → `build/wmark` |
| `smoke.sh` → `remote/smoke.py` | End-to-end test on the live service |
| `perf.sh` → `remote/perf.py` | End-to-end timing: upload files to the embed route, read them back |
| `logs.sh` | Tail `/opt/earmark/log/app.log` |
| `remote/earmark.service` | systemd unit (all non-secret config as `Environment=`) |
| `remote/earmark-site.conf`, `remote/earmark-site-http.conf` | Hetzner nginx sites for the subdomain (443, 80) |
| `remote/origin-earmark.conf` | Hetzner nginx location for the old `/earmark` address |
| `subdomain-setup.sh` | One-time, idempotent: certbot, ufw, linode-only catch-all, certificate, sites |
| `backup-setup.sh` | One-time, idempotent setup of the nightly backup (see Backup) |
| `backup-status.sh` | Last run, next run, newest files on the backup host |
| `remote/backup.sh`, `remote/earmark-backup.{service,timer}` | The nightly job on the app server |
| `remote/backup-receive.sh` | Forced command of the backup key on the backup host |

## Server layout

| Path | What |
|---|---|
| `/opt/earmark/code` | rsynced `server/` (incl. the release UI build in `resources/public/js`) |
| `/opt/earmark/bin/wmark` | engine CLI |
| `/opt/earmark/.env` | `WM_DB_URL` with the DB password (root:earmark 0640). Generated on the server, never leaves it |
| `/opt/earmark/data/payload-secret` | HMAC key for payload tags (earmark 0600), created on first start |
| `/opt/earmark/log/app.log` | stdout/stderr |
| `/opt/earmark/home` | `$HOME` of the service user (Maven cache) |
| `/opt/earmark/venv` | `opentimestamps-client` 0.8.0 (`ots`) |
| `/usr/local/bin/audiowmark` | built from the 0.6.5 tag, source in `/usr/local/src/audiowmark` |

**`payload-secret` and the `earmark` database are backed up nightly** (see Backup). Without the
secret no mark can be verified again: every artist would have to re-mark their tracks.

## Commands

```sh
infra/bootstrap.sh           # once per server; re-running is safe
infra/deploy.sh              # build + sync + restart
infra/deploy.sh --no-build   # sync + restart (server code only)
infra/smoke.sh               # login → register → embed → finalize → 15 s MP3 clip → read
infra/logs.sh
```

Desktop app pointed at production: `EARMARK_API=https://earmark.benjamin-schwerdtner.de ui/build-desktop.sh`.

## What bootstrap does

1. apt: ffmpeg, `libchromaprint-tools` (fpcalc), build deps for audiowmark (fftw, libsndfile,
   libgcrypt, zita-resampler, mpg123).
2. Builds audiowmark 0.6.5 into `/usr/local` (skipped if that version is installed).
3. System user `earmark`, the directories above.
4. venv with `opentimestamps-client==0.8.0`.
5. Postgres role + db `earmark` with a random password (passed to psql on stdin) → `.env`.
6. Installs and enables the unit.
7. Installs the nginx snippet, adds one `include` line before `location /` in
   `sites-enabled/summerfest` (backup: `/root/nginx-summerfest.pre-earmark`), `nginx -t`, reload;
   restores the backup if the test fails.

## Log

- **2026-10-28**: First deploy.
  - Bootstrap ran on the Hetzner box.
  - linode got `location ^~ /earmark` in the blog repo's `build/nginx/nginx.conf`, pushed with
    `build/deploy.sh nginx` (summerfest's pinned cert, so no new cert or ufw rule).
  - `infra/smoke.sh`: the 15 s MP3 clip read as `verified`, the unmarked original as `no-watermark`.
  - Headless browser through the public URL: `Verified`.
  - The smoke test left a work "Synthetic chord / Smoke Test" (account `smoke-test@earmark.invalid`)
    in the production DB; each smoke run adds another one.

- **2026-10-29**: Login mail over SMTP.
  - Sender `earmark@benjamin-schwerdtner.de` on `mail.benjamin-schwerdtner.de:587` (STARTTLS), the
    mail server in `~/repos/ftlm-mail` on the linode (Hetzner Cloud blocks outbound 25, not 587).
  - Password: `pass earmark-smtp-pw` → `WM_SMTP_PASSWORD` in `/opt/earmark/.env`; the rest is in the unit.
  - Addresses under `.invalid` still go to `app.log` (`LOGIN LINK for …`, never paste those lines:
    they are login tokens), so `infra/smoke.sh` keeps working.
  - `deploy.sh` now reinstalls the unit when it changed.
  - Verified: a login request for benjamin@ arrived from `Earmark <earmark@…>` with a valid DKIM
    signature; smoke test `verified` / `no-watermark`. Device sign-in and `WM_CORS_ORIGINS` code went
    live with this deploy.

- **2026-10-29**: Signed timestamps (RFC 3161) as the shown proof of date.
  - `wm.tsa` asks DigiCert (`http://timestamp.digicert.com`), falls back to FreeTSA, at finalize and on
    each edit; the 30-min job backfills versions without one. OpenTimestamps keeps running as the
    second, long-term proof. Override the TSAs with `WM_TSA_URLS` (comma separated).
  - Downloads per version: `proof.tsr`, `proof.ots`, `record.json` (the bytes both proofs cover).
    `openssl ts -verify -data record.json -in proof.tsr -CAfile /etc/ssl/certs/ca-certificates.crt`
    → OK for the demo work (a FreeTSA proof needs FreeTSA's own CA certificate instead).
  - All 4 final works in production were backfilled within a minute of the deploy.

- **2026-10-29**: Own engine. `wmark` is the Rust port of the Earmark prototype (engine/DESIGN.md) and
  needs no audiowmark, ffmpeg or fpcalc; `WM_ENGINE=earmark` (96-bit payloads). Works registered
  before with the audiowmark engine (test and demo works only) no longer read. Smoke test and website
  marking verified after the deploy. Bootstrap still installs audiowmark/ffmpeg/chromaprint; nothing
  uses them any more.

- **2026-12-07**: Nightly encrypted backup to the linode (`infra/backup-setup.sh`). First run stored
  a 35 kB file (database 8 MB on disk); its GPG recipient is the owner's encryption subkey, and the
  backup key was refused when it tried to run `ls`/`cat` on the backup host.

- **2026-12-07**: Engine with the ±20% tempo/pitch/speed search and the resampler fix
  (engine/DESIGN.md, Status 2026-12-07). Detect of a 3-minute track on this box: 4.3 s (was 3.0 s),
  using both vCPUs, peak 252 MB. Smoke test after the deploy: `verified` / `no-watermark`.
- **2026-12-20**: Engine with the adaptive embed strength (engine/DESIGN.md, Status 2026-12-11):
  tracks that hold the mark badly are marked up to 2× stronger. Smoke test after the deploy:
  `verified` / `no-watermark`. `infra/build-wmark.sh` now builds in a RAM-backed dir.
- **2026-12-29**: Branch `store` (licences, API keys, YouTube lookup, queue, purchase IDs, combined
  tempo+pitch search) and the move to https://earmark.benjamin-schwerdtner.de (`infra/subdomain-setup.sh`,
  then `deploy.sh`). Extra backup before the deploy; up after ~12 s; smoke test `verified` /
  `no-watermark`. The old `/earmark/api/` answers like the subdomain, other `/earmark` pages 301 to it.
  15-minute MP3 (320 kbit/s) on this box with summerfest running: embed 19.5 s, peak 1.6 GB; detect
  marked 6.6 s, unmarked 13.8 s, peak 0.5 GB.
- **2026-12-29**: summerfest stopped and disabled (data and uploads stay in /opt/summerfest; a copy of
  both is on the owner's PC). Earmark now shares the box only with thought-pump (-Xmx384m).
- **2026-12-29**: Engine with libFLAC, the faster coarse search and the fast embed verification
  (engine/DESIGN.md, the four 2026-12-29 sections). Smoke test `verified` / `no-watermark`. `wmark` alone,
  15-minute MP3: embed stereo 19.5 → 7.9 s (peak 1.6 → 0.54 GB), mono 4.8 s (83 MB FLAC); detect marked
  6.6 → 5.4 s, unmarked 13.8 → 10.4 s. Through the API (`perf.sh`, 127.0.0.1): 14:50 MP3 embed 8.7 s,
  detect marked 6.7 s, unmarked 10.6 s; 3-minute MP3 2.8 / 3.8 / 8.1 s.
- **2026-12-30**: Grid pass on every 2nd time scale and the first chunk only (stress benchmark unchanged,
  1569/1580). Smoke test `verified` / `no-watermark`. Through the API: detect unmarked 3-minute MP3
  8.1 → 4.9 s, 14:50 MP3 10.6 → 7.3 s; embed and detect marked unchanged (2.5 / 3.9 s, 8.9 / 6.5 s).

## Mail

| | |
|---|---|
| Transport | `wm.mail` (Jakarta Mail / Angus 2.0.5), chosen by `WM_SMTP_HOST`; unset = log only (dev) |
| Config | unit: `WM_SMTP_HOST`, `WM_SMTP_PORT`, `WM_SMTP_USER`, `WM_MAIL_FROM`; `.env`: `WM_SMTP_PASSWORD` |
| Rotate the password | `pass generate -f earmark-smtp-pw`, `~/repos/ftlm-mail/deploy.sh passwd earmark` (with `PASSWORD_FILE`), rewrite the `.env` line, restart |

## Backup

Nightly at 03:20 UTC (`earmark-backup.timer`, catches up after downtime) the app server runs
`/opt/earmark/bin/backup.sh`: `pg_dump -Fc earmark` plus `payload-secret`, tarred, encrypted with GPG
to the owner's public key (`BACKUP_GPG_FPR` in `deploy.env`) and streamed over ssh to
`earmark-backup@benjamin-schwerdtner.de:backups/earmark-<UTC time>.tar.gpg` on the linode.

- Plaintext exists only on tmpfs (`/run`) during the run. The backup host stores ciphertext only;
  the private key is on neither server.
- The app server's key (`/opt/earmark/backup/id_ed25519`) is bound to a forced command that writes
  one new file per connection: it cannot read, overwrite or delete older backups. Files older than
  30 days are pruned; at 200 files the receiver refuses.
- Status: `infra/backup-status.sh`. A failed run shows as `Result=exit-code` there and in
  `journalctl -u earmark-backup`; nothing sends an alert yet.

Restore (on a machine that holds the private key):

```sh
ssh root@<backup host> 'cat /home/earmark-backup/backups/earmark-<UTC time>.tar.gpg' | gpg -d | tar -x
## → earmark.pgdump, payload-secret
pg_restore --clean --if-exists -d earmark earmark.pgdump      # as postgres, service stopped
install -o earmark -g earmark -m 600 payload-secret /opt/earmark/data/payload-secret
```

## Rollback

- App: `ssh root@49.12.218.29 'systemctl disable --now earmark'`.
- Hetzner nginx: `cp /root/nginx-summerfest.pre-earmark /etc/nginx/sites-enabled/summerfest`
  (follow the symlink), `nginx -t && systemctl reload nginx`.
- linode: remove the earmark block from the blog repo's `build/nginx/nginx.conf`, then
  `build/deploy.sh nginx`.

## Open

- **Restore drill.** The backup's recipient key and the write-only key restriction are verified; a
  full decrypt + `pg_restore` into a scratch database has not been done yet.
- **Backup alerting.** A failed nightly run is only visible in `infra/backup-status.sh`.
- **Memory.** summerfest (-Xmx1024m) and earmark (-Xmx512m) share 3.8 GB without swap. Marking takes tracks
  of at most 15 minutes (`WMARK_MAX_MINUTES`): peak about 1.5 GB for 48 kHz stereo to FLAC. Reading takes about
  0.7 GB. Only one engine process runs at a time; the unit's `MemoryMax` ends it before the box runs out.
- **Tagging service.** Needs about 0.8 GB more, which this box does not have to spare. `deploy.sh` does not
  install it (`remote/earmark-tagger.service`); without `WM_TAGGER_URL` tag suggestions answer "not set up".
- **Upload limit on the linode.** Only the old `/earmark` address goes through it; its nginx allows 150 MB
  there. The subdomain allows 300 MB.
- A Hetzner Cloud project of its own once it has users ("partymaker" for now).
