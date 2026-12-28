<?php
/**
 * Background work that goes wrong: killed by the host, failed at earmark, no disk space.
 * Run by integration.sh.
 */

use Earmark_Store\{Api, Api_Exception, DB, Sale_Marking, Sales, Storage, Track, Track_Marking};

require '/tests/stubs.php';
require '/tests/helpers.php';

$killed = static function ( $kind, $id, $when ) {
	global $wpdb;
	exec( 'php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html eval-file /tests/killed.php ' . "$kind $id $when 2>/dev/null", $out, $code );
	$table = 'sale' === $kind ? 'sales' : 'tracks';
	DB::update( $table, array( 'locked_until' => 0 ), array( 'sale' === $kind ? 'id' : 'product_id' => $id ) ); // Half an hour later.
	return in_array( $code, array( 9, 137 ), true ); // Ended by SIGKILL, not by an error.
};
$posts  = static function () use ( $mock ) {
	return count( array_filter( $mock( 'state' )['requests'], static function ( $r ) {
		return 'POST' === $r['method'] && preg_match( '#/jobs$#', $r['path'] );
	} ) );
};
$run    = static function ( $id, $times = 5 ) {
	for ( $i = 0; $i < $times && 'marking' === Track::get( $id )['status']; $i++ ) {
		Track_Marking::run( $id );
	}
	return Track::get( $id );
};

echo "Runs that the host kills\n";
$a = $track( 'Killed', $prices, 'yes' );
$check( $killed( 'track', $a, 'upload' ) && '1' === Track::get( $a )['attempts'], 'a run killed while it uploads counts as an attempt' );
$mock( 'rules', array( 'rules' => array( array( 'method' => 'POST', 'path' => '/jobs$', 'status' => 429, 'times' => 3 ) ) ) ); // phpcs:ignore
$run( $a, 3 );
$check( '1' === Track::get( $a )['attempts'], 'waiting (429) does not' );
$mock( 'slow', array( 'ms' => 25000 ) );
$run( $a, 1 );
$row = Track::get( $a );
$check( 'marking' === $row['status'] && $row['job_id'] && '1' === $row['attempts'], 'nor does waiting for the job' );
$mock( 'slow', array( 'ms' => 0 ) );
sleep( 6 );
$check( $killed( 'track', $a, 'download' ) && '2' === Track::get( $a )['attempts'], 'a run killed while it downloads counts too' );
$row = $run( $a );
$check( 'ready' === $row['status'] && '0' === $row['attempts'], 'a later run that gets through finishes the track and resets the count' );

$b    = $track( 'Killed for good', $prices );
$runs = 0;
while ( $runs < 10 && $killed( 'track', $b, 'upload' ) ) {
	++$runs;
}
$row = Track::get( $b );
$check( 7 === $runs && 'failed' === $row['status'], "after 7 killed runs the next one gives up ($runs)" );
$check( false !== strpos( $row['error'], 'web host' ), 'and says that the host ends long requests' );

$o = $order( $a, 'creator' );
$o->payment_complete();
$s = $sale( $o );
DB::update( 'sales', array( 'attempts' => 6 ), array( 'id' => $s['id'] ) );
update_option( 'earmark_dev_mail', array(), false );
$check( $killed( 'sale', $s['id'], 'upload' ), 'a sale whose last attempt is killed' );
Sale_Marking::run( $s['id'] );
$mails = wp_json_encode( get_option( 'earmark_dev_mail' ) );
$check( 'failed' === $sale( $o )['status'] && false !== strpos( $mails, 'needs your attention' ) && false !== strpos( $mails, 'web host' ), 'fails, and the producer gets the usual mail' );
Sale_Marking::start( $s['id'] );
Sale_Marking::run( $s['id'] );
$check( 'ready' === $sale( $o )['status'], '"Try again" starts from zero' );

echo "Jobs that fail at earmark\n";
$c = $track( 'Restarted', $prices );
$mock( 'fail-jobs', array( 'jobs' => array( array( 'error' => 'The server was restarted.', 'retry' => true, 'limit' => null ) ) ) ); // phpcs:ignore
$run( $c, 1 );
$row = Track::get( $c );
$check( 'marking' === $row['status'] && '1' === $row['attempts'] && '' === $row['job_id'], 'retry: true: stays queued' );
$check( abs( as_next_scheduled_action( 'earmark_store_mark_track', array( $c ) ) - time() - 60 ) < 15, 'and is tried again after a minute' );
$check( 'ready' === $run( $c )['status'], 'then it works' );
$c = $track( 'Always restarted', $prices );
$mock( 'fail-jobs', array( 'jobs' => array_fill( 0, 20, array( 'error' => 'The server was restarted.', 'retry' => true, 'limit' => null ) ) ) ); // phpcs:ignore
$before = $posts();
$check( 'failed' === $run( $c, 20 )['status'] && 7 === $posts() - $before, 'not for ever: 7 attempts' );
$c = $track( 'Over the plan', $prices );
$mock( 'fail-jobs', array( 'jobs' => array( array( 'error' => 'the plan allows no more marked tracks', 'retry' => false, 'limit' => 'works' ) ) ) ); // phpcs:ignore
$row = $run( $c, 1 );
$check( 'limit' === $row['status'] && '' === $row['job_id'] && 'All marked tracks of your earmark plan are used.' === $row['error'], 'limit: works: waits for the plan like after HTTP 402' );
$c = $track( 'Broken', $prices );
$mock( 'fail-jobs', array( 'jobs' => array( array( 'error' => 'Not audio.', 'retry' => false, 'limit' => null ) ) ) ); // phpcs:ignore
$row = $run( $c, 1 );
$check( 'failed' === $row['status'] && false !== strpos( $row['error'], 'Not audio.' ), 'everything else is final' );
$mock( 'fail-jobs', array( 'jobs' => array() ) );

echo "A full disk\n";
$o = $order( $a, 'creator' );
$o->payment_complete();
$s = $sale( $o );
$downloads = static function () use ( $mock ) {
	return count( array_filter( $mock( 'state' )['requests'], static function ( $r ) {
		return preg_match( '#/files/marked$#', $r['path'] );
	} ) );
};
$before = $downloads();
$GLOBALS['earmark_free_space'] = 1000;
Sale_Marking::run( $s['id'] );
$s = $sale( $o );
$check( 'preparing' === $s['status'] && '1' === $s['attempts'] && false !== strpos( $s['error'], 'free space' ) && $downloads() === $before, 'a personal copy is not fetched without room for it' );
unset( $GLOBALS['earmark_free_space'] );
Sale_Marking::run( $s['id'] );
$check( 'ready' === $sale( $o )['status'], 'it is once there is room' );
$dir   = wp_upload_dir( null, false )['basedir'] . '/' . Storage::PREVIEW;
$count = count( glob( "$dir/*" ) );
$name  = Storage::new_name( 'tmp' );
$file  = Storage::create( $name );
fwrite( $file, str_repeat( 'x', 5000 ) );
fclose( $file );
$GLOBALS['earmark_disk_full'] = true;
$check( '' === Storage::publish_preview( $name ) && count( glob( "$dir/*" ) ) === $count, 'a preview copied only in part is refused and removed' );
$GLOBALS['earmark_disk_full'] = false;
$check( '' !== Storage::publish_preview( $name ), 'a complete one is taken' );
Storage::delete( $name );

echo "Too large for earmark\n";
$c = $track( 'Too large', $prices );
$mock( 'rules', array( 'rules' => array( array( 'method' => 'POST', 'path' => '/jobs$', 'status' => 413, 'times' => 1 ) ) ) ); // phpcs:ignore
$row = $run( $c, 1 );
$check( 'failed' === $row['status'] && false !== strpos( $row['error'], 'too large' ) && ! preg_match( '/\d/', $row['error'] ), '413: explained without naming a size' );

$finish();
