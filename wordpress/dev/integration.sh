#!/usr/bin/env bash
## Checks money, races, limits and storage inside the running test shop, including two real processes
## that pay for the same exclusive licence at the same moment. Ends with an error if anything fails.
set -euo pipefail
cd "$(dirname "$0")"
failed=0
for part in integration money work; do
  ./wp.sh eval-file "/tests/$part.php" || { echo "$part.php failed"; failed=1; }
done
echo "Exclusive licence: 8 processes pay at once"
ids=$(./wp.sh eval-file /tests/race-setup.php)
read -r product orders <<< "$ids"
[ "$(wc -w <<< "$orders")" = 8 ] || { echo "  FAIL no orders to race with"; exit 1; }
pids=()
for order in $orders; do
  ./wp.sh eval "while ( microtime( true ) < $(( $(date +%s) + 12 )) ) { usleep( 500 ); } wc_get_order( $order )->payment_complete();" &
  pids+=($!)
done
for pid in "${pids[@]}"; do wait "$pid"; done
won=$(./wp.sh eval "\$n = 0; foreach ( explode( ' ', '$orders' ) as \$o ) { foreach ( Earmark_Store\\Sales::of_order( \$o ) as \$s ) { \$n += 'conflict' === \$s['status'] ? 0 : 1; } } echo \$n;")
if [ "$won" = 1 ]; then echo "  ok   exactly one of them got it"; else echo "  FAIL $won got it"; failed=1; fi
echo "Constants in wp-config.php"
constant() { ## what, definition, PHP expression that has to be true
  local answer
  answer=$(./wp.sh eval "echo ( $3 ) ? 'yes' : 'no';" --exec="$2") || answer=error
  if [ "$answer" = yes ]; then echo "  ok   $1"; else echo "  FAIL $1 ($answer)"; failed=1; fi
}
constant "folder outside the web root" "define( 'EARMARK_STORE_DIR', '/tmp/earmark-private' );" \
  'true === Earmark_Store\Storage::check( true ) && "/tmp/earmark-private" === Earmark_Store\Storage::folder()'
constant "the key constant is used instead of the saved key" "define( 'EARMARK_STORE_API_KEY', 'emk_not_a_real_key' );" \
  'Earmark_Store\Settings::key_is_constant() && is_wp_error( Earmark_Store\Api::test() )'
exit "$failed"
