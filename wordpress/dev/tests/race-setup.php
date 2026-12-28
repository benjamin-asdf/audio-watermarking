<?php
/**
 * A finished track with an exclusive licence and eight unpaid orders for it. Prints the ids.
 */

use Earmark_Store\{Track, Track_Marking};

require '/tests/helpers.php';
$product_id = $track( 'Race', $prices );
for ( $i = 0; $i < 5 && 'marking' === Track::get( $product_id )['status']; $i++ ) {
	Track_Marking::run( $product_id );
}
$ids = array( $product_id );
for ( $i = 0; $i < 8; $i++ ) {
	$ids[] = $order( $product_id, 'exclusive' )->get_id();
}
echo implode( ' ', $ids );
