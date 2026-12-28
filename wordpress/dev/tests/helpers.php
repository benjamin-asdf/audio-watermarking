<?php
/**
 * Shared by the tests behind the browser: checks, the mock's controls, tracks and orders.
 */

use Earmark_Store\{DB, Licences, Modules, Sales, Storage, Track};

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
$notes  = static function ( $order ) {
	return implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
};
$finish = static function () use ( &$failed ) {
	echo $failed ? "\n$failed failed\n" : "\nall passed\n";
	exit( $failed ? 1 : 0 );
};

set_transient( 'earmark_dev_pause', 1, 900 ); // See mu-plugins/earmark-dev-pause.php.
register_shutdown_function( 'delete_transient', 'earmark_dev_pause' );
Modules::set( 'purchase_ids', true );
Modules::set( 'ai', false ); // Its jobs have their own test and would count here.
$mock( 'plan', array() );
$mock( 'rules', array( 'rules' => array() ) );
$mock( 'fail-jobs', array( 'jobs' => array() ) );
$mock( 'slow', array( 'ms' => 0 ) );
$mock( 'expire', array() );
Licences::all( true ); // The mock forgets newer versions when it starts.
$prices = array(
	'creator'   => '19',
	'exclusive' => '490',
);
