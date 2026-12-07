#!/usr/bin/env bash
## Installed by infra/backup-setup.sh as /opt/earmark/bin/backup.sh, run nightly by earmark-backup.timer.
## Dumps the earmark database and the payload secret, encrypts both to the owner's public key and
## streams the result to the backup host. Plaintext only ever exists on tmpfs (/run); the backup
## host stores ciphertext it cannot read.
set -euo pipefail
umask 077
ROOT=/opt/earmark
. "$ROOT/backup/backup.env"   ## BACKUP_TARGET (user@host), BACKUP_GPG_FPR; no secrets

work="$(mktemp -d /run/earmark-backup.XXXXXX)"
trap 'rm -rf "$work"' EXIT

runuser -u postgres -- pg_dump -Fc earmark > "$work/earmark.pgdump"
cp "$ROOT/data/payload-secret" "$work/payload-secret"

tar -C "$work" -cf - earmark.pgdump payload-secret \
  | gpg --homedir "$ROOT/backup/gnupg" --batch --yes --trust-model always \
        --encrypt --recipient "$BACKUP_GPG_FPR" \
  | ssh -i "$ROOT/backup/id_ed25519" -o BatchMode=yes -o ConnectTimeout=20 \
        -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes \
        -o UserKnownHostsFile="$ROOT/backup/known_hosts" "$BACKUP_TARGET"
