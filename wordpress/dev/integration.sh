#!/usr/bin/env bash
## Checks races, limits and storage inside the running test shop, including two real processes that
## pay for the same exclusive licence at the same moment.
set -euo pipefail
cd "$(dirname "$0")"
./wp.sh eval-file /tests/integration.php
echo "Exclusive licence: 8 processes pay at once"
ids=$(./wp.sh eval-file /tests/race-setup.php)
read -r product orders <<< "$ids"
pids=()
for order in $orders; do
  ./wp.sh eval "while ( microtime( true ) < $(( $(date +%s) + 12 )) ) { usleep( 500 ); } wc_get_order( $order )->payment_complete();" &
  pids+=($!)
done
for pid in "${pids[@]}"; do wait "$pid"; done
won=$(./wp.sh eval "\$n = 0; foreach ( explode( ' ', '$orders' ) as \$o ) { foreach ( Earmark_Store\\Sales::of_order( \$o ) as \$s ) { \$n += 'conflict' === \$s['status'] ? 0 : 1; } } echo \$n;")
if [ "$won" = 1 ]; then echo "  ok   exactly one of them got it"; else echo "  FAIL $won got it"; exit 1; fi
echo "Constants in wp-config.php"
constant() { ./wp.sh eval "$2" --exec="$1"; }
constant "define( 'EARMARK_STORE_DIR', '/tmp/earmark-private' );" \
  'echo true === Earmark_Store\Storage::check( true ) && "/tmp/earmark-private" === Earmark_Store\Storage::folder() ? "  ok   " : "  FAIL ", "folder outside the web root\n";'
constant "define( 'EARMARK_STORE_API_KEY', 'emk_not_a_real_key' );" \
  'echo Earmark_Store\Settings::key_is_constant() && is_wp_error( Earmark_Store\Api::test() ) ? "  ok   " : "  FAIL ", "the key constant is used instead of the saved key\n";'
