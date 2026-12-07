#!/usr/bin/env bash
## Shows the last backup run, the next one, and the newest files on the backup host.
. "$(dirname "$0")/_lib.sh"
remote "systemctl show earmark-backup.service -p Result -p ExecMainStatus -p ExecMainExitTimestamp;
  systemctl list-timers earmark-backup.timer --no-pager | sed -n 1,2p"
ssh -o BatchMode=yes "$BACKUP_ADMIN" \
  "d=\$(getent passwd '$BACKUP_USER' | cut -d: -f6)/backups; echo \"\$(ls \"\$d\" | wc -l) backups in \$d, newest:\"; ls -lt \"\$d\" | sed -n 2,4p"
