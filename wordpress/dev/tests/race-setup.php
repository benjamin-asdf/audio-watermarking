<?php
/**
 * A finished track with an exclusive licence and eight unpaid orders for it. Prints the ids.
 */
global $wpdb;
$product_id = (int) $wpdb->get_var( "SELECT MAX(product_id) FROM {$wpdb->prefix}earmark_tracks WHERE status = 'ready'" );
$wpdb->delete( "{$wpdb->prefix}earmark_exclusive", array( 'product_id' => $product_id ) ); // Unsold again, for repeated runs.
$variation  = Earmark_Store\Track::variations( $product_id )['exclusive'];
$ids        = array( $product_id );
for ( $i = 0; $i < 8; $i++ ) {
	$order = wc_create_order();
	$order->add_product( $variation );
	$order->calculate_totals();
	$ids[] = $order->get_id();
}
echo implode( ' ', $ids );
