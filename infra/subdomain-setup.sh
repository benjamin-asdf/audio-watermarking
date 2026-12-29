#!/usr/bin/env bash
## One-time, idempotent: serve earmark directly at https://$EARMARK_HOST from the Hetzner box.
## Needs the DNS records (A 49.12.218.29, AAAA 2a01:4f8:c015:26d8::1) to resolve already.
##  1. certbot; ufw opens 80 and 443 to everyone
##  2. the shared catch-all 443 block (summerfest, thought-pump, old /earmark) stays linode-only, now in nginx
##  3. port-80 site, certificate by webroot, then the 443 site
## Afterwards infra/deploy.sh switches the app to the root path (earmark.service) and keeps the sites current.
. "$(dirname "$0")/_lib.sh"
EARMARK_HOST=earmark.benjamin-schwerdtner.de
LINODE_IP=170.187.190.198

echo "==> DNS"
## Public resolver: the box's own one may still cache the answer from before the record existed.
remote "dig +short A $EARMARK_HOST @1.1.1.1 | grep -qx '49.12.218.29'" || { echo "$EARMARK_HOST does not resolve to the box yet"; exit 1; }

echo "==> certbot"
remote "command -v certbot >/dev/null || DEBIAN_FRONTEND=noninteractive apt-get install -y -q certbot >/dev/null"

echo "==> Catch-all stays linode-only"
remote "set -e
  printf 'allow $LINODE_IP;\ndeny all;\n' > /etc/nginx/snippets/linode-only.conf
  site=\$(readlink -f /etc/nginx/sites-enabled/summerfest)
  if ! grep -q 'include snippets/linode-only.conf' \"\$site\"; then
    cp \"\$site\" /root/nginx-summerfest.pre-subdomain
    sed -i '0,/^\s*server_name _;/s//&\n    include snippets\/linode-only.conf;/' \"\$site\"
    nginx -t 2>/dev/null || { cp /root/nginx-summerfest.pre-subdomain \"\$site\"; echo 'nginx rejected it, restored'; exit 1; }
    systemctl reload nginx
  fi"

echo "==> Port 80 site and certificate"
rsync -a -e 'ssh -o BatchMode=yes' "$INFRA_DIR/remote/earmark-site-http.conf" "$REMOTE_HOST:/etc/nginx/sites-enabled/earmark-http"
remote "set -e; mkdir -p /var/www/letsencrypt; ufw allow 80/tcp >/dev/null; nginx -t 2>/dev/null; systemctl reload nginx
  [ -d /etc/letsencrypt/live/$EARMARK_HOST ] || certbot certonly -q --webroot -w /var/www/letsencrypt -d $EARMARK_HOST \
    --agree-tos --register-unsafely-without-email --non-interactive
  mkdir -p /etc/letsencrypt/renewal-hooks/deploy
  printf '#!/bin/sh\nsystemctl reload nginx\n' > /etc/letsencrypt/renewal-hooks/deploy/reload-nginx
  chmod 755 /etc/letsencrypt/renewal-hooks/deploy/reload-nginx"

echo "==> 443 site"
rsync -a -e 'ssh -o BatchMode=yes' "$INFRA_DIR/remote/earmark-site.conf" "$REMOTE_HOST:/etc/nginx/sites-enabled/earmark"
remote "set -e; nginx -t 2>/dev/null || { rm /etc/nginx/sites-enabled/earmark; echo 'nginx rejected the 443 site, removed'; exit 1; }
  systemctl reload nginx; ufw allow 443/tcp >/dev/null; systemctl is-active -q certbot.timer && echo 'renewal timer active'"
echo "==> Done. Next: infra/deploy.sh (app moves to the root path)"
