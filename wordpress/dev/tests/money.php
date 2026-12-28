<?php
/**
 * Nothing is delivered before money has arrived, and a sale ends when the money is gone again.
 * Also: refunds, the public record around an exclusive sale, free licences. Run by integration.sh.
 */

use Earmark_Store\{Catalogue, DB, Exclusive, Modules, Sale_Marking, Sales, Settings, Storage, Track, Track_Marking};

require '/tests/helpers.php';

global $wpdb;
$ready    = static function ( $title, $prices, $personal = 'no' ) use ( $track ) {
	$id = $track( $title, $prices, $personal );
	for ( $i = 0; $i < 5 && 'marking' === Track::get( $id )['status']; $i++ ) {
		Track_Marking::run( $id );
	}
	return $id;
};
$gateways = WC()->payment_gateways()->payment_gateways();
$pay      = static function ( $order, $method ) use ( $gateways ) {
	$order->set_payment_method( $gateways[ $method ] );
	$order->save();
	$gateways[ $method ]->process_payment( $order->get_id() );
	return wc_get_order( $order->get_id() );
};
$by_hand  = static function ( $order, $status ) { // As the order screen does it.
	$order = wc_get_order( $order->get_id() );
	$order->update_status( $status, '', true );
	return wc_get_order( $order->get_id() );
};
$open     = static function ( $order ) use ( $sale ) {
	return Sales::of_order( $order->get_id() ) && Sales::is_open( $sale( $order ), wc_get_order( $order->get_id() ) );
};
$page     = static function ( $order ) {
	ob_start();
	Sales::show_in_order( wc_get_order( $order->get_id() ) );
	return ob_get_clean();
};
$offer    = static function ( $id ) use ( $mock ) { // The public record at earmark.
	return array_column( $mock( 'state' )['works'], 'record', 'id' )[ Track::get( $id )['work_id'] ];
};
$ids_of   = static function ( $record ) {
	return isset( $record['licences'] ) ? implode( ',', array_column( $record['licences'], 'id' ) ) : null;
};
$mailed   = static function ( $order ) { // Mails to the producer about an order that waits.
	return count( array_filter( get_option( 'earmark_dev_mail', array() ), static function ( $mail ) use ( $order ) {
		return false !== strpos( $mail['subject'], 'needs your attention' ) && preg_match( '/Order ' . $order->get_id() . '\b/', $mail['message'] );
	} ) );
};
$a        = $ready( 'Money', $prices );
wp_set_current_user( 1 );

echo "Cash on delivery\n";
$o = $pay( $order( $a, 'creator' ), 'cod' );
$check( $o->is_paid() && ! $o->get_date_paid(), 'WooCommerce calls the order "processing" without a date of payment' );
$check( ! Sales::of_order( $o->get_id() ), 'nothing is delivered' );
$check( false !== strpos( $notes( $o ), 'Waiting for payment' ), 'the order tells the producer' );
$check( false !== strpos( $page( $o ), 'as soon as the seller has confirmed your payment' ), 'the buyer sees that the music waits for the payment' );
$check( false !== strpos( Sales::section_text( $o ), 'as soon as the seller has confirmed your payment' ), 'also in text mails' );
ob_start();
foreach ( $o->get_items() as $item_id => $item ) {
	Sales::show_in_admin( $item_id, $item );
}
$check( false !== strpos( ob_get_clean(), 'Waiting for payment' ), 'the order line shows it too' );
$check( 1 === $mailed( $o ), 'and the producer gets a mail' );
$by_hand( $o, 'pending' );
wc_get_order( $o->get_id() )->update_status( 'processing' );
$check( ! Sales::of_order( $o->get_id() ) && 1 === $mailed( $o ), 'only one mail per order' );
$o = $by_hand( $o, 'completed' );
$check( $open( $o ), 'delivered when the producer completes the order' );
$check( false === strpos( $page( $o ), 'confirmed your payment' ), 'and the hint is gone' );
$o = $pay( $order( $a, 'creator' ), 'cod' );
$o->payment_complete();
$check( $open( $o ), 'also when a gateway reports the payment later' );
$o = $pay( $order( $a, 'exclusive' ), 'cod' );
$check( ! Exclusive::is_sold( $a ) && 'publish' === get_post_status( $a ), 'an unpaid exclusive licence is not sold' );
$by_hand( $o, 'cancelled' );
$shirt = new WC_Product_Simple();
$shirt->set_name( 'Shirt' );
$shirt->set_regular_price( '9' );
$shirt->save();
$o = $order( $a, 'creator' );
$o->add_product( $shirt );
$o->calculate_totals();
$o = $pay( $o, 'cod' );
$check( 'processing' === $o->get_status() && ! Sales::of_order( $o->get_id() ), 'together with a shirt: nothing is delivered' );
$mixed = static function () use ( $order, $a, $shirt ) {
	$o = $order( $a, 'creator' );
	$o->add_product( $shirt );
	$o->calculate_totals();
	return $o;
};

echo "Bank transfer and cheque\n";
foreach ( array( 'bacs' => 'processing', 'cheque' => 'completed' ) as $method => $status ) { // phpcs:ignore
	$o = $pay( $order( $a, 'creator' ), $method );
	$check( 'on-hold' === $o->get_status() && ! Sales::of_order( $o->get_id() ), "$method: waits on hold" );
	update_option( 'earmark_dev_mail', array(), false );
	$o = $by_hand( $o, $status );
	$check( $open( $o ), "$method: delivered when the producer sets the order to $status" );
	$check( false !== strpos( wp_json_encode( get_option( 'earmark_dev_mail' ) ), 'earmark_file=audio' ), "$method: the mail to the buyer has the link" );
}

$o = $pay( $order( $a, 'creator' ), 'bacs' );
$q = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $o->get_id() );
$q->set_param( 'status', 'processing' );
$check( 200 === rest_do_request( $q )->get_status() && $open( $o ), 'on hold to processing through the REST API (app): delivered' );
$o = $pay( $order( $a, 'creator' ), 'bacs' );
update_option( 'earmark_dev_mail', array(), false );
wc_get_order( $o->get_id() )->update_status( 'processing' );
$check( $open( $o ) && ! $mailed( $o ), 'on hold to processing by another plugin: delivered, no mail to the producer' );
$check( false !== strpos( wp_json_encode( get_option( 'earmark_dev_mail' ) ), 'earmark_file=audio' ), 'and the mail to the buyer has the link' );
$instant = static function () {
	return 'processing';
};
add_filter( 'woocommerce_bacs_process_payment_order_status', $instant );
$o = $pay( $mixed(), 'bacs' );
remove_filter( 'woocommerce_bacs_process_payment_order_status', $instant );
$check( $o->get_date_paid() && ! Sales::of_order( $o->get_id() ) && 1 === $mailed( $o ), 'bank transfer set up to skip "on hold", with a shirt: waits, although WooCommerce notes a date of payment' );

echo "Other ways to pay\n";
$o = $mixed();
$o->update_status( 'processing' );
$check( $o->get_date_paid() && ! Sales::of_order( $o->get_id() ), 'a gateway that only says "processing", with a shirt: waits' );
$o = $mixed();
update_option( 'earmark_dev_mail', array(), false );
$o->payment_complete();
$check( 'processing' === $o->get_status() && $open( $o ), 'a gateway that reports the payment, with a shirt: delivered' );
$check( false !== strpos( wp_json_encode( get_option( 'earmark_dev_mail' ) ), 'earmark_file=audio' ) && ! $mailed( $o ), 'the order mail has the link' );
$o = $order( $a, 'creator' );
$q = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $o->get_id() );
$q->set_param( 'set_paid', true );
rest_do_request( $q );
$check( $open( $o ), 'marked as paid through the REST API: delivered' );
$o = $by_hand( $pay( $order( $a, 'creator' ), 'bacs' ), 'processing' );
$check( $open( $o ), 'payment only authorised, set to processing by hand: delivered' );
wc_get_order( $o->get_id() )->update_status( 'failed' );
$check( 'cancelled' === $sale( $o )['status'] && ! $open( $o ), 'the capture fails afterwards: the sale is closed' );
$o = $order( $a, 'creator' );
$o->payment_complete();
$check( $open( $o ), 'a gateway that reports the payment: delivered' );
$o = $order( $a, 'creator' );
$o->update_status( 'processing' );
$check( ! Sales::of_order( $o->get_id() ), 'a gateway that only says "processing": waits for the producer' );
$free = $ready( 'Gift', array( 'creator' => '0' ), 'yes' );
$o    = $order( $free, 'creator' );
$o->payment_complete();
$check( $open( $o ), 'a free order is delivered' );
$check( '0' === $sale( $o )['personal'] && Track::get( $free )['marked'] === $sale( $o )['file'], 'with the shared file, although the track gives personal copies' );
$o = $order( $free, 'creator' );
$o->update_status( 'processing' );
$check( $open( $o ), 'also when it only becomes "processing"' );

echo "Cancelled or failed after the payment\n";
$b = $ready( 'Cancelled', $prices, 'yes' );
foreach ( array( 'cancelled', 'failed' ) as $status ) {
	$o = $order( $b, 'creator' );
	$o->payment_complete();
	$s = $sale( $o );
	Sale_Marking::run( $s['id'] );
	$s = $sale( $o );
	$check( $open( $o ) && $s['purchase_id'], "$status: delivered with a purchase ID before" );
	wc_get_order( $o->get_id() )->update_status( $status );
	$check( 'cancelled' === $sale( $o )['status'] && ! $open( $o ) && ! Storage::exists( $s['file'] ), "$status: download closed, copy deleted" );
	$check( false !== strpos( $notes( $o ), 'cancelled or its payment failed' ), "$status: the order has a note" );
	$check( false !== strpos( $page( $o ), 'This order was cancelled' ), "$status: the buyer sees why" );
	$o2 = wc_get_order( $o->get_id() );
	$o2->payment_complete();
	Sale_Marking::run( $s['id'] );
	$check( 'preparing' === $sale( $o )['status'] && $s['purchase_id'] === $sale( $o )['purchase_id'], "$status, paid again: waits until the old purchase ID is revoked" );
	Sales::revoke_remote( $s['id'] );
	$check( true === array_column( $mock( 'state' )['purchases'], 'revoked', 'id' )[ $s['purchase_id'] ], "$status: purchase ID revoked at earmark" );
	Sale_Marking::run( $s['id'] );
	$n = $sale( $o );
	$check( $open( $o ) && $n['purchase_id'] && $n['purchase_id'] !== $s['purchase_id'] && $n['buyer_id'] !== $s['buyer_id'], "$status, paid again: delivered with a new purchase ID" );
	$check( $n['token'] === $s['token'], "$status, paid again: the links in old mails work again" );
}
$o = $order( $a, 'creator' );
$o->payment_complete();
$by_hand( $o, 'cancelled' );
$o = $pay( $by_hand( $o, 'pending' ), 'cod' );
$check( $o->get_date_paid() && 'cancelled' === $sale( $o )['status'], 'ordered again with cash on delivery: the old payment does not count' );
$o = $by_hand( $o, 'completed' );
$check( $open( $o ), 'until the producer confirms the new one' );
$by_hand( $o, 'cancelled' );
$by_hand( $o, 'refunded' );
$check( 'revoked' === $sale( $o )['status'], 'refunded after it was cancelled: shown as refunded' );
$by_hand( $o, 'completed' );
$check( 'revoked' === $sale( $o )['status'], 'a refund stays final' );

$fail  = static function ( $status, $times ) use ( $mock ) {
	$mock( 'rules', array( 'rules' => array( array( 'method' => 'POST', 'path' => '/revoke$', 'status' => $status, 'times' => $times ) ) ) ); // phpcs:ignore
};
$again = static function ( $id, $licence = 'creator' ) use ( $order, $sale, $by_hand ) { // Delivered, cancelled; the revocation is pending.
	$o = $order( $id, $licence );
	$o->payment_complete();
	Sale_Marking::run( $sale( $o )['id'] );
	return $by_hand( $o, 'cancelled' );
};

echo "The old purchase ID cannot be revoked\n";
foreach ( array( 404 ) as $code ) {
	$o   = $again( $b );
	$old = $sale( $o );
	$o   = $by_hand( $o, 'completed' );
	$fail( $code, 1 );
	Sales::revoke_remote( $old['id'] );
	$check( false !== strpos( $notes( $o ), 'could not be revoked' ) && false !== strpos( $notes( $o ), $old['purchase_id'] ), "$code: the producer learns which one" );
	Sale_Marking::run( $old['id'] );
	$n = $sale( $o );
	$check( $open( $o ) && $n['purchase_id'] && $n['purchase_id'] !== $old['purchase_id'], "$code: the buyer who paid again is served" );
}
$o   = $again( $b );
$old = $sale( $o );
$fail( 404, 9 );
Sales::revoke_remote( $old['id'] );
as_unschedule_all_actions( 'earmark_store_revoke', array( (int) $old['id'] ) );
Earmark_Store\Marking::watch();
$check( ! as_next_scheduled_action( 'earmark_store_revoke', array( (int) $old['id'] ) ) && 'cancelled' === $sale( $o )['status'], 'without a new payment it ends too, and is not tried for ever' );
$o   = $by_hand( $again( $b ), 'completed' );
$id  = $sale( $o )['id'];
$fail( 503, 9 );
$check( false !== strpos( $page( $o ), 'a few minutes' ), 'normally the buyer reads "a few minutes"' );
foreach ( array( 1, 2, 3 ) as $i ) {
	Sales::revoke_remote( $id );
}
$check( false === strpos( $page( $o ), 'a few minutes' ) && false !== strpos( $page( $o ), 'takes longer than usual' ), 'during a long outage not any more' );
$fail( 503, 0 );
Sales::revoke_remote( $id );
Sale_Marking::run( $id );
$check( $open( $o ), 'after the outage the copy is delivered' );
$o = $order( $b, 'creator' );
$o->payment_complete();
DB::update( 'sales', array( 'attempts' => 3 ), array( 'id' => $sale( $o )['id'] ) );
$check( false === strpos( $page( $o ), 'a few minutes' ), 'the same for a first purchase' );
foreach ( array( 401, 403 ) as $code ) {
	$o   = $again( $b );
	$old = $sale( $o );
	$fail( $code, 1 );
	Sales::revoke_remote( $old['id'] );
	$check( 'pending' === $sale( $o )['revoke_state'] && as_next_scheduled_action( 'earmark_store_revoke', array( (int) $old['id'] ) ), "$code, the key has to be corrected: tried again later" );
	Sales::revoke_remote( $old['id'] );
	$check( true === array_column( $mock( 'state' )['purchases'], 'revoked', 'id' )[ $old['purchase_id'] ], "$code: revoked once the key works" );
}

echo "Paid again while the revocation is pending, and somebody else wants the track\n";
foreach ( array( 'creator', 'exclusive' ) as $licence ) {
	$d = $ready( "Pending $licence", $prices, 'yes' );
	$o = $again( $d, $licence );
	wp_update_post( array( 'ID' => $d, 'post_status' => 'publish' ) ); // phpcs:ignore
	$rival = $order( $d, 'exclusive' );
	$o     = $by_hand( $o, 'completed' );
	$rival->payment_complete();
	$check( 'exclusive' === $licence ? 'conflict' === $sale( $rival )['status'] : 'conflict' !== $sale( $rival )['status'], "$licence: the other exclusive order " . ( 'exclusive' === $licence ? 'comes too late' : 'gets the track' ) );
	Sales::revoke_remote( $sale( $o )['id'] );
	Sale_Marking::run( $sale( $o )['id'] );
	$check( $open( $o ), "$licence: the one that paid first is delivered" );
}
$d = $ready( 'Conflict', $prices, 'yes' );
$o = $again( $d );
$order( $d, 'exclusive' )->payment_complete();
$o = $by_hand( $o, 'completed' );
$check( 'conflict' === $sale( $o )['status'], 'paid again after an exclusive sale: conflict' );
$by_hand( $o, 'refunded' );
$old = $sale( $o );
Sales::revoke_remote( $old['id'] );
$check( true === array_column( $mock( 'state' )['purchases'], 'revoked', 'id' )[ $old['purchase_id'] ], 'and the old purchase ID is revoked all the same' );

echo "Exclusive licence\n";

Track::send_record( $a );
$record = $offer( $a );
$check( 'creator,exclusive' === $ids_of( $record ) && ! isset( $record['license'] ), 'the public record offers both licences' );
$single = $offer( $free );
$check( 'creator' === $ids_of( $single ) && ! isset( $single['licence'] ), 'a single licence is an offer too, never "licence"' );
$early = $order( $a, 'creator' );
$early->payment_complete();
as_unschedule_all_actions( 'earmark_store_record', array( $a ) );
$o = $order( $a, 'exclusive' );
$o->payment_complete();
$check( Exclusive::is_sold( $a ) && 'private' === get_post_status( $a ), 'sold: the track leaves the store' );
$check( (bool) as_next_scheduled_action( 'earmark_store_record', array( $a ) ), 'sold: the record is updated in the background' );
Track::send_record( $a );
$record = $offer( $a );
$check( ! isset( $record['licences'] ) && 'Sold exclusively. No further licences are available; licences granted earlier stay valid.' === ( $record['license'] ?? '' ), 'sold: the record offers nothing any more' );
as_unschedule_all_actions( 'earmark_store_record', array( $a ) );
Track::check_records( $a - 1 );
$check( ! as_next_scheduled_action( 'earmark_store_record', array( $a ) ), 'and the daily check is content with it' );
$check( $open( $early ), 'an earlier sale stays valid' );
$late    = $order( $a, 'creator' );
$refused = '';
try {
	Sales::claim( $late );
} catch ( Exception $e ) {
	$refused = $e->getMessage();
}
$check( false !== strpos( $refused, 'sold exclusively' ), 'the checkout refuses an order for another licence' );
$by_hand( $o, 'cancelled' );
$check( ! Exclusive::get( $a ) && 'private' === get_post_status( $a ), 'cancelled: free again, but private until the producer publishes it' );
Track::send_record( $a );
$check( isset( $offer( $a )['license'] ), 'the record offers nothing while the track is private' );
foreach ( array( 'private', 'draft' ) as $hidden ) {
	wp_update_post( array( 'ID' => $a, 'post_status' => $hidden, 'post_title' => "Money, $hidden" ) ); // phpcs:ignore
	DB::update( 'tracks', array( 'artist' => "Artist $hidden", 'isrc' => 'DEABC2600001' ), array( 'product_id' => $a ) );
	$saved = Settings::all();
	Settings::save( array( 'contact' => "contact $hidden" ) );
	Track::send_record( $a );
	Settings::save( $saved );
	$record = $offer( $a );
	$check( "Money, $hidden" === $record['title'] && isset( $record['license'] ) && ! isset( $record['licences'] ), "$hidden: nor after changes to title, artist, ISRC and contact" );
}
DB::update( 'tracks', array( 'artist' => '' ), array( 'product_id' => $a ) );
$saved = Settings::all();
Settings::save( array( 'artist' => 'Another Default' ) );
Track::send_record( $a );
Settings::save( $saved );
$check( 'Another Default' === $offer( $a )['artist'] && ! isset( $offer( $a )['licences'] ), 'nor when the default artist changes' );
$refused = '';
try {
	Sales::claim( $late );
} catch ( Exception $e ) {
	$refused = $e->getMessage();
}
$check( '' === $refused, 'the checkout takes such an order again' );
wp_update_post( array( 'ID' => $a, 'post_status' => 'publish' ) ); // phpcs:ignore
$check( (bool) as_next_scheduled_action( 'earmark_store_record', array( $a ) ), 'published again: the record is updated in the background' );
Track::send_record( $a );
$record = $offer( $a );
$check( 'creator,exclusive' === $ids_of( $record ) && ! isset( $record['license'] ), 'published again: the licences are offered again' );
wp_update_post( array( 'ID' => $a, 'post_status' => 'private' ) ); // phpcs:ignore
Track::send_record( $a );
$check( isset( $offer( $a )['licences'] ), 'hidden later for another reason: not called sold' );
wp_update_post( array( 'ID' => $a, 'post_status' => 'publish' ) ); // phpcs:ignore
$other = $order( $a, 'exclusive' );
$other->payment_complete();
$o = $by_hand( $o, 'completed' );
$check( 'conflict' === $sale( $o )['status'] && $open( $other ), 'paid again after somebody else bought it: not delivered, to be refunded' );

echo "Refunds of one order with two tracks\n";
$c  = $ready( 'Second', $prices );
$c2 = $ready( 'Third', $prices );
$o  = wc_create_order();
foreach ( array( $c, $c2 ) as $id ) {
	$o->add_product( Track::variations( $id )['creator'] );
}
$o->calculate_totals();
$o->payment_complete();
$items  = array_keys( $o->get_items() );
$refund = static function ( $amount, $lines ) use ( $o ) {
	wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => $amount, 'line_items' => $lines ) ); // phpcs:ignore
};
$states = static function () use ( $o ) {
	return implode( ',', array_column( Sales::of_order( $o->get_id() ), 'status' ) );
};
$refund( 5, array( $items[0] => array( 'qty' => 0, 'refund_total' => 5 ) ) );
$check( 'ready,ready' === $states(), 'part of a price as goodwill: both stay valid' );
$refund( 3, array() );
$check( 'ready,ready' === $states(), 'an amount without a line: both stay valid' );
$refund( 14, array( $items[0] => array( 'qty' => 1, 'refund_total' => 14 ) ) );
$check( 'revoked,ready' === $states(), 'one track refunded: only this one is revoked' );
$check( Sales::is_open( Sales::of_order( $o->get_id() )[ $items[1] ], wc_get_order( $o->get_id() ) ), 'the other can still be downloaded' );
$by_hand( $o, 'processing' );
$by_hand( $o, 'completed' );
$check( 'revoked,ready' === $states(), 'a change of the status does not bring the refunded one back' );
$by_hand( $o, 'cancelled' );
$by_hand( $o, 'completed' );
$check( 'revoked,ready' === $states(), 'nor does cancelling and completing the order' );

echo "Names\n";
$name     = get_option( 'blogname' );
$settings = Settings::all();
Settings::save( array( 'artist' => '' ) );
update_option( 'blogname', "Ben's Beats & Co" );
$check( "Ben's Beats & Co" === Track::record( Track::get( $c ) )['artist'], 'the site title is registered as it reads' );
DB::update( 'tracks', array( 'artist' => '' ), array( 'product_id' => $c ) );
$wpdb->update( $wpdb->posts, array( 'post_title' => 'R&amp;B Nights' ), array( 'ID' => $c ) ); // As WordPress stores it for an author.
clean_post_cache( $c );
Modules::set( 'tags', true );
$_GET['em_q'] = 'r&b nights';
$found        = Catalogue::search( Catalogue::params() );
Modules::set( 'tags', false );
$check( in_array( $c, $found['ids'], true ), 'a title with "&" is found on the music page' );
update_option( 'blogname', html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) );
Settings::save( $settings );

$finish();
