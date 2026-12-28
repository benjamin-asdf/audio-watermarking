<?php
/**
 * A finished track with an exclusive licence and eight unpaid orders for it. Prints the ids.
 */
$product_id = (int) $GLOBALS['wpdb']->get_var( "SELECT t.product_id FROM {$GLOBALS['wpdb']->prefix}earmark_tracks t LEFT JOIN {$GLOBALS['wpdb']->prefix}earmark_exclusive e ON e.product_id = t.product_id WHERE t.status = 'ready' AND e.product_id IS NULL ORDER BY t.product_id DESC LIMIT 1" );
$variation  = Earmark_Store\Track::variations( $product_id )['exclusive'];
$ids        = array( $product_id );
for ( $i = 0; $i < 8; $i++ ) {
	$order = wc_create_order();
	$order->add_product( $variation );
	$order->calculate_totals();
	$ids[] = $order->get_id();
}
echo implode( ' ', $ids );
