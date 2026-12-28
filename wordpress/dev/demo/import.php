<?php
/**
 * Fills the test shop with the demo catalogue in /tmp/demo: products, licences, tags, albums, music
 * page; marks every track through the mock. Run by demo/run.sh.
 */

use Earmark_Store\{Albums, Catalogue, DB, Modules, Settings, Storage, Tags, Track, Track_Marking};

require_once ABSPATH . 'wp-admin/includes/image.php';
wp_set_current_user( 1 );
$data = json_decode( file_get_contents( '/tmp/demo/tracks.json' ), true );
Settings::save_key( trim( file_get_contents( '/tmp/demo/key' ) ) );
Settings::save(
	array(
		'artist'   => 'Lena Fuchs',
		'format'   => 'flac',
		'licences' => array( 'creator' => '19', 'commercial' => '79', 'exclusive' => '490' ),
		'modules'  => array( 'albums', 'tags', 'ai' ),
		'ai_auto'  => false,
	)
);
update_option( 'blogname', 'Lena Fuchs' );
update_option( 'blogdescription', 'Music for pictures' );
Albums::register();
Tags::register();

$cover = static function ( $name ) {
	$file = wp_upload_bits( "$name.jpg", null, file_get_contents( "/tmp/demo/covers/$name.jpg" ) )['file'];
	$id   = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => $name, 'post_status' => 'inherit' ), $file );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
	return $id;
};
$prices = array(
	array( 'free-credit' => '0', 'creator' => '19', 'commercial' => '79', 'exclusive' => '490' ),
	array( 'creator' => '19', 'commercial' => '79', 'exclusive' => '490' ),
	array( 'creator' => '29', 'commercial' => '120' ),
);
$by_album = array();
$by_mood  = array();
$total    = count( $data['tracks'] );
foreach ( $data['tracks'] as $i => list( $album, $title, $bpm, $key, $genre, $mood, $instrument, $keyword ) ) {
	$product = new WC_Product_Variable();
	$product->set_name( $title );
	$product->set_status( 'publish' );
	$product->set_date_created( time() - ( $i + 1 ) * 2 * DAY_IN_SECONDS );
	$product->set_short_description( 'Instrumental. Delivered as a lossless file.' );
	$id = $product->save();
	Track::create( $id );
	$name = Storage::new_name( 'masters' );
	$file = Storage::create( $name );
	fwrite( $file, file_get_contents( sprintf( '/tmp/demo/audio/%02d.flac', $i ) ) );
	fclose( $file );
	Track::set_master( $id, $name, sanitize_title( $title ) . '.flac' );
	Track::sync_variations( $id, $prices[ $i % 3 ] );
	if ( $i < $total - 4 || '' === $album ) { // Four tracks stay untagged for the suggestions page.
		Tags::store( $id, compact( 'genre', 'mood', 'instrument', 'keyword', 'bpm', 'key' ) );
	}
	DB::update( 'tracks', array( 'status' => 'marking' ), array( 'product_id' => $id ) );
	for ( $try = 0; $try < 5 && 'ready' !== Track::get( $id )['status']; $try++ ) {
		Track_Marking::run( $id );
	}
	$by_album[ $album ][] = $id;
	foreach ( explode( ',', strtolower( $mood ) ) as $m ) {
		$by_mood[ $m ][] = $id;
	}
	echo $i + 1, ' ', Track::get( $id )['status'], "\n";
}
$covers = array();
$add    = static function ( $in, $kind, $ids, $age ) use ( $cover ) {
	$id = wp_insert_post( array( 'post_type' => Albums::TYPE, 'post_status' => 'publish', 'post_title' => $in['title'], 'post_content' => $in['text'], 'post_date' => gmdate( 'Y-m-d H:i:s', time() - $age * WEEK_IN_SECONDS ) ) );
	set_post_thumbnail( $id, $cover( $in['art'] ) );
	update_post_meta( $id, Albums::META, implode( ',', $ids ) );
	update_post_meta( $id, Albums::KIND, $kind );
};
foreach ( $data['albums'] as $i => $album ) {
	$add( $album, 'album', $by_album[ $album['id'] ], $i + 1 );
}
foreach ( $data['playlists'] as $i => $list ) {
	$add( $list, 'playlist', array_slice( $by_mood[ $list['pick'][0] ], 0, 7 ), $i + 1 );
}
Catalogue::create_page();
update_option( 'earmark_store_flush', 1 );
echo Catalogue::page_url(), "\n";
