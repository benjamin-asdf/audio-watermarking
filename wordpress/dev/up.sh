#!/usr/bin/env bash
## Starts the test shop on http://localhost:8105 (WordPress, WooCommerce, mock API on :8112).
## To test without touching this shop's data, see compose.test.yml (own volumes).
## Generated passwords and keys go to $EARMARK_WP_STATE (default ~/.cache/earmark-wp), mode 700.
set -euo pipefail
cd "$(dirname "$0")"
. ./state-dir.sh

new_secret() { ## file, prefix, mode
  [ -s "$1" ] || printf '%s%s' "${2:-}" "$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')" > "$1"
  chmod "${3:-600}" "$1"
}
mkdir -p "$EARMARK_WP_STATE/api"
chmod 700 "$EARMARK_WP_STATE"
## The containers read these as other users; the directory above keeps them private on the host.
new_secret "$EARMARK_WP_STATE/db" "" 644
new_secret "$EARMARK_WP_STATE/api/store" emk_ 644
new_secret "$EARMARK_WP_STATE/api/read" emk_ 644
new_secret "$EARMARK_WP_STATE/admin"

docker compose up -d --build --quiet-pull 2>&1 | tail -n 8

wait_for() { ## seconds, what, command…
  local deadline=$((SECONDS + $1)) what=$2; shift 2
  until "$@" >/dev/null 2>&1; do
    if [ $SECONDS -ge $deadline ]; then echo "Gave up waiting for $what" >&2; exit 1; fi
    sleep 1
  done
}
wait_for 120 "WordPress files" docker exec earmark-wp-cli test -f /var/www/html/wp-config.php
wait_for 120 "the database" docker exec earmark-wp-db healthcheck.sh --connect --innodb_initialized
case ${COMPOSE_FILE:-} in *compose.real.yml*) ;; *) wait_for 60 "the mock API" curl -sf http://localhost:8112/api/tags ;; esac

if ! ./wp.sh core is-installed 2>/dev/null; then
  ## The password comes from stdin; WP-CLI echoes it, so the output is dropped.
  ./wp.sh core install --url=http://localhost:8105 --title="Test Beats" --admin_user=producer \
    --admin_email=producer@example.test --skip-email --prompt=admin_password \
    < "$EARMARK_WP_STATE/admin" >/dev/null 2>&1
  ./wp.sh core is-installed
  ## Before WooCommerce is there: this starts a second WP-CLI with PHP's default memory limit.
  ./wp.sh rewrite structure '/%postname%/' --quiet
fi
if ! ./wp.sh plugin is-active earmark-store 2>/dev/null; then
  ./wp.sh plugin is-installed woocommerce || ./wp.sh plugin install woocommerce --quiet
  ./wp.sh plugin activate woocommerce --quiet
  ## Right after its activation WooCommerce ends some WP-CLI runs early and silently, so both steps
  ## are repeated until their effect is there.
  configured() { ./wp.sh eval-file /tests/setup-shop.php && [ "$(./wp.sh option get woocommerce_currency)" = EUR ]; }
  activated() { ./wp.sh plugin activate earmark-store && ./wp.sh plugin is-active earmark-store; }
  wait_for 60 "the shop settings" configured
  wait_for 60 "the plugin" activated
fi
echo "Shop: http://localhost:8105  user: producer  password: in $EARMARK_WP_STATE/admin"
