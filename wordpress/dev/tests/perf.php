<?php
/**
 * How long the music page takes with 2,000 tracks. Adds rows without audio (about a minute), measures
 * search and page, and removes them again: ./perf.sh
 */

use Earmark_Store\{Catalogue, DB, Modules, Tags, Track};

global $wpdb;
$count = 2000;
$words = array( 'night', 'river', 'glass', 'engine', 'paper', 'signal', 'harbour', 'ember', 'velvet', 'static' );
$pools = array(
	'genre'      => 24,
	'mood'       => 24,
	'instrument' => 30,
	'keyword'    => 300,
);
$before = Earmark_Store\Settings::get( 'modules' );
Modules::set( 'albums', true );
Modules::set( 'tags', true );
Tags::register();
wp_defer_term_counting( true );
$like = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'ready' LIMIT 1", DB::table( 'tracks' ) ), ARRAY_A );
if ( ! $like ) {
	echo "Needs one finished track, i.e. run after the browser test\n";
	exit( 1 );
}
$licences = array_map( array( Track::class, 'licence_of' ), Track::variations( $like['product_id'] ) );
$terms    = array();
foreach ( $pools as $category => $size ) {
	for ( $i = 0; $i < $size; $i++ ) {
		$made                   = wp_insert_term( "perf $category $i", Tags::TAXONOMIES[ $category ] );
		$terms[ $category ][ $i ] = (int) $made['term_taxonomy_id'];
	}
}
mt_srand( 1 );
$ids = array();
for ( $i = 0; $i < $count; $i++ ) {
	$title = $words[ mt_rand( 0, 9 ) ] . ' ' . $words[ mt_rand( 0, 9 ) ] . " $i";
	$wpdb->insert( $wpdb->posts, array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => $title, 'post_name' => "perf-$i", 'post_date' => '2020-01-01 00:00:00', 'post_date_gmt' => '2020-01-01 00:00:00', 'post_modified' => '2020-01-01 00:00:00', 'post_modified_gmt' => '2020-01-01 00:00:00', 'post_content' => '', 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) ); // phpcs:ignore
	$id    = (int) $wpdb->insert_id;
	$ids[] = $id;
	$wpdb->insert( DB::table( 'tracks' ), array( 'product_id' => $id, 'bpm' => mt_rand( 60, 180 ), 'music_key' => array_rand( Tags::keys() ), 'updated_at' => time(), 'locked_until' => 0 ) + array_diff_key( $like, array( 'work_id' => 1 ) ) ); // phpcs:ignore
	$rows = array();
	foreach ( array( 'genre' => 2, 'mood' => 3, 'instrument' => 3, 'keyword' => 6 ) as $category => $n ) { // phpcs:ignore
		foreach ( (array) array_rand( $terms[ $category ], $n ) as $k ) {
			$rows[] = "($id," . $terms[ $category ][ $k ] . ')';
		}
	}
	$wpdb->query( "INSERT INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id) VALUES " . implode( ',', $rows ) ); // phpcs:ignore
	wp_set_object_terms( $id, 'variable', 'product_type' );
	if ( $i < 60 ) { // The first pages have licences to draw.
		foreach ( $licences as $licence ) {
			$v = $wpdb->insert( $wpdb->posts, array( 'post_type' => 'product_variation', 'post_status' => 'publish', 'post_parent' => $id, 'post_title' => $title, 'post_content' => '', 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) ); // phpcs:ignore
			$v = (int) $wpdb->insert_id;
			foreach ( array( '_price' => '19', '_regular_price' => '19', '_stock_status' => 'instock', '_virtual' => 'yes', '_earmark_licence' => $licence, '_earmark_document' => 'licences/' . $licence['sha256'] . '.php' ) as $key => $value ) { // phpcs:ignore
				add_post_meta( $v, $key, $value );
			}
		}
	}
}
$time   = static function ( $what, $run ) {
	$ms = array();
	for ( $i = 0; $i < 7; $i++ ) {
		Catalogue::forget();
		wp_cache_flush();
		$start = microtime( true );
		$out   = $run();
		$ms[]  = 1000 * ( microtime( true ) - $start );
	}
	sort( $ms );
	printf( "  %-44s median %4d ms, slowest %4d ms   %s\n", $what, $ms[3], $ms[6], $out );
	return $ms[3];
};
$params = static function ( $in = array() ) {
	$_GET = $in;
	return Catalogue::params();
};
$n      = static function ( $found ) {
	return count( $found['ids'] ) . ' tracks';
};
echo "$count tracks with 14 tags each, 378 different tags, nothing cached\n";
$slow   = array();
$slow[] = $time( 'search: no filter', static function () use ( $params, $n ) { return $n( Catalogue::search( $params() ) ); } ); // phpcs:ignore
$slow[] = $time( 'search: two tags and BPM', static function () use ( $params, $n ) { return $n( Catalogue::search( $params( array( 'em_genre' => 'perf-genre-3', 'em_mood' => 'perf-mood-5', 'em_bpm_min' => '80', 'em_bpm_max' => '160' ) ) ) ); } ); // phpcs:ignore
$slow[] = $time( 'search: words', static function () use ( $params, $n ) { return $n( Catalogue::search( $params( array( 'em_q' => 'river glass' ) ) ) ); } ); // phpcs:ignore
$page   = $time( 'whole music page, 25 tracks with licences', static function () use ( $params ) { $params(); return round( strlen( Catalogue::html() ) / 1024 ) . ' kB'; } ); // phpcs:ignore
file_put_contents( '/tmp/perf-ids', implode( ',', $ids ) );
file_put_contents( '/tmp/perf-modules', wp_json_encode( $before ) );
$ok = max( $slow ) < 150 && $page < 600;
echo $ok ? "  ok   search below 150 ms, page below 600 ms\n" : "  FAIL too slow\n";
exit( $ok ? 0 : 1 );
