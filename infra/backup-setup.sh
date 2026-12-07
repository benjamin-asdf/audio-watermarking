#!/usr/bin/env bash
## One-time, idempotent setup of the nightly backup: app server → backup host, encrypted to
## BACKUP_GPG_FPR (public key taken from the local keyring). Re-running is safe.
## Usage: infra/backup-setup.sh
. "$(dirname "$0")/_lib.sh"
SSH="ssh -o BatchMode=yes -o ConnectTimeout=15"
backup_admin() { $SSH "$BACKUP_ADMIN" "$@"; }
BDIR="$REMOTE_ROOT/backup"

echo "==> App server: backup dir, ssh key, public GPG key"
remote "install -d -m 700 '$BDIR' '$BDIR/gnupg' \
  && { [ -f '$BDIR/id_ed25519' ] || ssh-keygen -q -t ed25519 -N '' -C earmark-backup -f '$BDIR/id_ed25519'; }"
gpg --export --armor "$BACKUP_GPG_FPR" \
  | remote "gpg --homedir '$BDIR/gnupg' --batch --quiet --import"
pubkey="$(remote "cat '$BDIR/id_ed25519.pub'")"

echo "==> Backup host: user $BACKUP_USER, receive script, restricted key"
scp -q -o BatchMode=yes "$INFRA_DIR/remote/backup-receive.sh" "$BACKUP_ADMIN:/usr/local/bin/earmark-backup-receive"
## Alpine: adduser -D leaves the account locked ('!'), which sshd rejects; '*' = no password, key login only.
backup_admin "set -eu
  chmod 755 /usr/local/bin/earmark-backup-receive
  id '$BACKUP_USER' >/dev/null 2>&1 || adduser -D -s /bin/sh '$BACKUP_USER'
  echo '$BACKUP_USER:*' | chpasswd -e >/dev/null 2>&1
  home=\$(getent passwd '$BACKUP_USER' | cut -d: -f6)
  install -d -m 700 -o '$BACKUP_USER' -g '$BACKUP_USER' \"\$home/.ssh\" \"\$home/backups\"
  printf '%s\n' 'command=\"/usr/local/bin/earmark-backup-receive\",restrict $pubkey' > \"\$home/.ssh/authorized_keys\"
  chown '$BACKUP_USER:$BACKUP_USER' \"\$home/.ssh/authorized_keys\"; chmod 600 \"\$home/.ssh/authorized_keys\""

echo "==> App server: pin the backup host's key, install script + units"
hostkey="$(backup_admin "cat /etc/ssh/ssh_host_ed25519_key.pub" | cut -d' ' -f1,2)"
printf '%s %s\n' "$BACKUP_HOST" "$hostkey" | remote "cat > '$BDIR/known_hosts'"
printf 'BACKUP_TARGET=%s@%s\nBACKUP_GPG_FPR=%s\n' "$BACKUP_USER" "$BACKUP_HOST" "$BACKUP_GPG_FPR" \
  | remote "cat > '$BDIR/backup.env'"
rsync -a -e 'ssh -o BatchMode=yes' "$INFRA_DIR/remote/backup.sh" "$REMOTE_HOST:$REMOTE_ROOT/bin/backup.sh"
rsync -a -e 'ssh -o BatchMode=yes' "$INFRA_DIR/remote/earmark-backup.service" "$INFRA_DIR/remote/earmark-backup.timer" \
  "$REMOTE_HOST:/etc/systemd/system/"
remote "chmod 700 '$REMOTE_ROOT/bin/backup.sh' && chown root:root '$REMOTE_ROOT/bin/backup.sh' \
  && chmod 644 /etc/systemd/system/earmark-backup.service /etc/systemd/system/earmark-backup.timer \
  && systemctl daemon-reload && systemctl enable --now earmark-backup.timer"

echo "==> First run"
remote "systemctl start earmark-backup.service" || { remote "journalctl -u earmark-backup -n 15 --no-pager"; exit 1; }
"$INFRA_DIR/backup-status.sh"
