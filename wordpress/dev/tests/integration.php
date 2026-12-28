<?php
/**
 * Checks behind the browser test: limits and expiry at earmark, races, late payments, storage.
 * Run with ./integration.sh (needs a set up shop, i.e. after the browser test).
 */

use Earmark_Store\{Api, DB, Exclusive, Licences, Modules, Sale_Marking, Sales, Storage, Track, Track_Marking};

$failed = 0;
$check  = static function ( $ok, $what ) use ( &$failed ) {
	$failed += $ok ? 0 : 1;
	echo $ok ? '  ok   ' : '  FAIL ', $what, "\n";
};
$mock   = static function ( $path, $body = null ) {
	$r = null === $body ? wp_remote_get( EARMARK_STORE_API_URL . "/_mock/$path" )
		: wp_remote_post( EARMARK_STORE_API_URL . "/_mock/$path", array( 'body' => wp_json_encode( $body ) ) );
	return json_decode( wp_remote_retrieve_body( $r ), true );
};
$track  = static function ( $title, $prices, $personal = 'no' ) {
	$product = new WC_Product_Variable();
	$product->set_name( $title );
	$product->set_status( 'publish' );
	$id = $product->save();
	Track::create( $id );
	DB::update( 'tracks', array( 'personal' => $personal ), array( 'product_id' => $id ) );
	$name = Storage::new_name( 'masters' );
	$file = Storage::create( $name );
	// One second of 8 kHz mono silence.
	fwrite( $file, 'RIFF' . pack( 'V', 36 + 16000 ) . 'WAVEfmt ' . pack( 'VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16 ) . 'data' . pack( 'V', 16000 ) . str_repeat( "\0", 16000 ) );
	fclose( $file );
	Track::set_master( $id, $name, 'silence.wav' );
	Track::sync_variations( $id, $prices );
	DB::update( 'tracks', array( 'status' => 'marking' ), array( 'product_id' => $id ) );
	return $id;
};
$order  = static function ( $product_id, $licence ) {
	$variation = Track::variations( $product_id )[ $licence ];
	$order     = wc_create_order();
	$order->set_billing_email( 'late@example.test' );
	$item = $order->get_item( $order->add_product( $variation ) );
	$item->update_meta_data( '_earmark_licence', Track::licence_of( $variation ) );
	$item->save();
	$order->calculate_totals();
	return $order;
};
$sale   = static function ( $order ) {
	return array_values( Sales::of_order( $order->get_id() ) )[0];
};

echo "Limits and expiry at earmark\n";
Modules::set( 'purchase_ids', true );
Modules::set( 'ai', false ); // Its jobs have their own test and would count here.
$mock( 'plan', array() );
$mock( 'rules', array( 'rules' => array() ) );
$mock( 'slow', array( 'ms' => 0 ) );
$mock( 'expire', array() );
$prices = array(
	'creator'   => '19',
	'exclusive' => '490',
);
$a      = $track( 'Limits', $prices, 'yes' );
$mock( 'rules', array( 'rules' => array( array( 'method' => 'POST', 'path' => '/jobs$', 'status' => 429, 'times' => 1 ) ) ) ); // phpcs:ignore
Track_Marking::run( $a );
$row = Track::get( $a );
$check( 'marking' === $row['status'] && '0' === $row['attempts'] && '' === $row['error'], '429: waits without counting a failure' );
$check( as_next_scheduled_action( 'earmark_store_mark_track', array( $a ) ) > time() + 30, '429: comes back a minute later' );
global $wpdb;
$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$other->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', substr( DB_NAME . '.' . $wpdb->prefix . 'earmark_upload', -64 ) ) );
$before = count( $mock( 'state' )['requests'] );
Track_Marking::run( $a );
$jobs = array_filter( array_slice( $mock( 'state' )['requests'], $before ), static function ( $r ) {
	return 'POST' === $r['method'] && preg_match( '#/jobs$#', $r['path'] );
} );
$check( ! $jobs, 'no second upload while another one runs' );
$other->close();

$mock( 'rules', array( 'rules' => array( array( 'method' => 'GET', 'path' => '/files/preview$', 'status' => 500, 'times' => 1 ) ) ) ); // phpcs:ignore
Track_Marking::run( $a );
$first = Track::get( $a );
$check( 'marking' === $first['status'] && $first['job_id'] && '1' === $first['attempts'], 'broken download of a result: job is kept for the retry' );
$mock( 'expire', array() );
Track_Marking::run( $a );
$check( '' === Track::get( $a )['work_id'], 'job expired before it was fetched: a new work is needed' );
Track_Marking::run( $a );
$row = Track::get( $a );
$check( 'ready' === $row['status'] && $row['work_id'] !== $first['work_id'], 'the track gets ready with the new work' );
$check( 0 === array_sum( json_decode( $row['peaks'], true ) ), 'silence is accepted (all peaks 0)' );

echo "Lost answer to an upload (409)\n";
$o = $order( $a, 'creator' );
$o->payment_complete();
$s = $sale( $o );
$mock( 'rules', array( 'rules' => array( array( 'method' => 'GET', 'path' => '/api/jobs/', 'status' => 500, 'times' => 1 ) ) ) ); // phpcs:ignore
Sale_Marking::run( $s['id'] );
$old = $sale( $o );
DB::update( 'sales', array( 'job_id' => '' ), array( 'id' => $s['id'] ) ); // As if the answer had never arrived.
Sale_Marking::run( $s['id'] );
Sale_Marking::run( $s['id'] );
$new = $sale( $o );
$check( 'ready' === $new['status'] && $new['purchase_id'] !== $old['purchase_id'], 'the sale is delivered with a new purchase' );
$revoked = array_column( $mock( 'state' )['purchases'], 'revoked', 'id' );
$check( true === $revoked[ $old['purchase_id'] ] && false === $revoked[ $new['purchase_id'] ], 'only the old purchase is revoked' );

echo "Refund while the copy is being made\n";
$o = $order( $a, 'creator' );
$o->payment_complete();
$s = $sale( $o );
Api::call( 'POST', '/api/works/' . $row['work_id'] . '/purchases', array( 'buyer-id' => $s['buyer_id'], 'licence' => array( 'id' => 'creator', 'version' => json_decode( $s['licence'], true )['version'] ) ) ); // phpcs:ignore
DB::update( 'sales', array( 'work_id' => $row['work_id'] ), array( 'id' => $s['id'] ) );
$o->update_status( 'refunded' );
Sale_Marking::run( $s['id'] );
Sales::revoke_remote( $s['id'] );
$s        = $sale( $o );
$purchase = array_column( $mock( 'state' )['purchases'], null, 'buyer-id' )[ $s['buyer_id'] ];
$check( 'revoked' === $s['status'] && 'done' === $s['revoke_state'] && $purchase['revoked'], 'a purchase whose number never arrived is found and revoked' );

echo "Exclusive licence: late payments\n";
$late      = $order( $a, 'creator' );
$exclusive = $order( $a, 'exclusive' );
$rival     = $order( $a, 'exclusive' );
$late->update_status( 'on-hold' );
$check( Exclusive::reserve( $a, $exclusive->get_id() ) && ! Exclusive::reserve( $a, $rival->get_id() ), 'only one order can reserve it' );
$wpdb->update( DB::table( 'exclusive' ), array( 'created_at' => time() - 4000 ), array( 'product_id' => $a ) );
$check( Exclusive::reserve( $a, $rival->get_id() ), 'an unpaid reservation ends after an hour' );
$exclusive->payment_complete();
$rival->payment_complete();
$late->payment_complete();
$check( 'conflict' !== $sale( $exclusive )['status'], 'the first paid order gets it' );
$check( 'conflict' === $sale( $rival )['status'] && 'conflict' === $sale( $late )['status'], 'later payments are not delivered and marked for a refund' );
$check( 'private' === get_post_status( $a ), 'the track has left the store' );
$exclusive->update_status( 'refunded' );
$check( null === Exclusive::get( $a ) && 'private' === get_post_status( $a ), 'after a refund it can be sold again, but only once the producer publishes it' );

echo "Storage\n";
$check( true === Storage::check( true ), 'the probe passes' );
$folder = Storage::folder();
$leak   = static function ( $pre, $args, $url ) use ( $folder ) { // A server that hands out PHP files as text.
	$path = $folder . '/tmp/' . basename( $url );
	return false !== strpos( $url, '/tmp/' ) ? array( 'response' => array( 'code' => 200 ), 'body' => file_get_contents( $path ), 'headers' => array() ) : $pre; // phpcs:ignore
};
add_filter( 'pre_http_request', $leak, 10, 3 );
$check( is_wp_error( Storage::check( true ) ), 'a server that hands out the files is detected' );
remove_filter( 'pre_http_request', $leak, 10 );
Storage::check( true );
foreach ( array( '../wp-config.php', 'masters/../../x.php', '/etc/passwd', "masters/" . str_repeat( 'a', 32 ) . ".php\n" ) as $bad ) {
	$check( '' === Storage::path( $bad ), 'not a private file name: ' . trim( $bad ) );
}
$t = Track::get( $a );
wp_delete_post( $a, true );
$check( ! Storage::exists( $t['master'] ) && ! Storage::exists( $t['marked'] ), 'deleting the product deletes its files' );

echo $failed ? "\n$failed failed\n" : "\nall passed\n";
exit( $failed ? 1 : 0 );
