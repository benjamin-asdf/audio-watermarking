#!/bin/sh
## Installed by infra/backup-setup.sh on the backup host as /usr/local/bin/earmark-backup-receive.
## Forced command of the backup key: stores stdin as one new dated file and nothing else. The key
## can neither read, overwrite nor delete older backups; pruning is by age only.
set -eu
umask 077
dir="$HOME/backups"
keep_days=30
max_files=200
mkdir -p "$dir"

if [ "$(find "$dir" -name 'earmark-*.tar.gpg' | wc -l)" -ge "$max_files" ]; then
  echo "refused: $max_files backups already stored" >&2; exit 1
fi

f="$dir/earmark-$(date -u +%Y%m%dT%H%M%SZ).tar.gpg"
cat > "$f.part"
size="$(wc -c < "$f.part")"
if [ "$size" -lt 1000 ]; then
  rm -f "$f.part"; echo "refused: only $size bytes received" >&2; exit 1
fi
mv "$f.part" "$f"
find "$dir" -name 'earmark-*.tar.gpg' -mtime "+$keep_days" -exec rm -f {} +
find "$dir" -name '*.part' -mtime +1 -exec rm -f {} +
echo "stored $(basename "$f") ($size bytes)"
