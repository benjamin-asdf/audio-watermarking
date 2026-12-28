<?php
/**
 * Removes what perf.php added.
 */
global $wpdb;
$ids = file_exists( '/tmp/perf-ids' ) ? array_filter( array_map( 'intval', explode( ',', file_get_contents( '/tmp/perf-ids' ) ) ) ) : array();
if ( $ids ) {
	$list = implode( ',', $ids );
	// phpcs:disable
	$wpdb->query( "DELETE m FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.ID IN ($list) OR p.post_parent IN ($list)" );
	$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ($list) OR post_parent IN ($list)" );
	$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ($list)" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}earmark_tracks WHERE product_id IN ($list)" );
	// phpcs:enable
	unlink( '/tmp/perf-ids' );
}
$wpdb->query( "DELETE t, x FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} x ON x.term_id = t.term_id WHERE t.slug LIKE 'perf-%'" );
if ( file_exists( '/tmp/perf-modules' ) ) {
	Earmark_Store\Settings::save( array( 'modules' => json_decode( file_get_contents( '/tmp/perf-modules' ), true ) ) );
	unlink( '/tmp/perf-modules' );
}
wp_cache_flush();
echo "cleaned up\n";
