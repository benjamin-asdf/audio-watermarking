<?php
/**
 * Download route for buyers.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * The only way to a private file. A link carries a random key of its sale. Every request checks that
 * the order is still paid and not refunded, and a login if WooCommerce is set to require one.
 */
class Downloads {
	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_serve' ), 5 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_status' ) );
	}

	/**
	 * Link to a file of a sale.
	 *
	 * @param array  $sale Sale.
	 * @param string $what audio or licence.
	 */
	public static function url( array $sale, $what ) {
		return add_query_arg(
			array(
				'earmark_file' => $what,
				'sale'         => $sale['id'],
				'key'          => $sale['token'],
			),
			home_url( '/' )
		);
	}

	/**
	 * Sale for a key, or null.
	 *
	 * @param int    $sale_id Sale.
	 * @param string $key     Key from the link.
	 */
	private static function sale( $sale_id, $key ) {
		$sale = DB::row( 'sales', 'id', $sale_id );
		return $sale && '' !== $sale['token'] && hash_equals( $sale['token'], $key ) ? $sale : null;
	}

	/**
	 * Ends the request with a message.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function refuse( $message, $status = 403 ) {
		wp_die( esc_html( $message ), esc_html__( 'Download', 'earmark-store' ), array( 'response' => (int) $status ) );
	}

	/**
	 * Answers download links.
	 */
	public static function maybe_serve() {
		// The links are used from mails, so there is no nonce; the random key is the permission.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['earmark_file'], $_GET['sale'], $_GET['key'] ) ) {
			return;
		}
		$what = sanitize_key( $_GET['earmark_file'] );
		$sale = self::sale( absint( $_GET['sale'] ), sanitize_key( $_GET['key'] ) );
		// phpcs:enable
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- known to cache plugins.
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( ! $sale || ! in_array( $what, array( 'audio', 'licence' ), true ) ) {
			self::refuse( __( 'This download link is not valid.', 'earmark-store' ) );
		}
		$order = wc_get_order( $sale['order_id'] );
		if ( ! Sales::is_open( $sale, $order ) ) {
			self::refuse( __( 'This download is not available. The order may be unpaid, refunded or still being prepared.', 'earmark-store' ) );
		}
		if ( $order->get_customer_id() && 'yes' === get_option( 'woocommerce_downloads_require_login' ) && get_current_user_id() !== $order->get_customer_id() ) {
			if ( ! is_user_logged_in() ) {
				auth_redirect();
			}
			self::refuse( __( 'Please log in with the account that bought this track.', 'earmark-store' ) );
		}
		$licence = json_decode( $sale['licence'], true );
		$base    = $sale['artist'] . ' - ' . $sale['title'];
		if ( 'audio' === $what ) {
			$wav = 'wav' === $sale['file_format'];
			self::send( $sale['file'], "$base." . ( $wav ? 'wav' : 'flac' ), $wav ? 'audio/wav' : 'audio/flac' );
		} else {
			$pdf = 'pdf' === $licence['type'];
			self::send( $sale['document'], "$base - {$licence['name']} v{$licence['version']}." . ( $pdf ? 'pdf' : 'txt' ), $pdf ? 'application/pdf' : 'text/plain; charset=utf-8' );
		}
	}

	/**
	 * Streams a private file as an attachment; supports resuming.
	 *
	 * @param string $name     Storage name.
	 * @param string $filename Name for the buyer.
	 * @param string $type     Content type.
	 */
	private static function send( $name, $filename, $type ) {
		$handle = Storage::open( $name );
		if ( ! $handle ) {
			wc_get_logger()->error( 'File of a sale is missing.', array( 'source' => 'earmark-store' ) );
			self::refuse( __( 'The file is missing. Please contact the seller.', 'earmark-store' ), 404 );
		}
		$size  = Storage::size( $name );
		$start = 0;
		$end   = $size - 1;
		$range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
		if ( preg_match( '/^bytes=(\d*)-(\d*)$/D', $range, $m ) && '' !== $m[1] . $m[2] ) {
			$start = '' === $m[1] ? max( 0, $size - (int) $m[2] ) : (int) $m[1];
			$end   = '' === $m[1] || '' === $m[2] ? $end : min( $end, (int) $m[2] );
			if ( $start > $end ) {
				status_header( 416 );
				header( "Content-Range: bytes */$size" );
				exit;
			}
			status_header( 206 );
			header( "Content-Range: bytes $start-$end/$size" );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions -- disabled on some hosts.
		}
		$filename = trim( preg_replace( '#[\x00-\x1f\x7f"\\\\/:*?<>|%]+#', ' ', $filename ) );
		$ascii    = preg_replace( '/[^\x20-\x7e]+/', '_', remove_accents( $filename ) );
		header( 'Content-Type: ' . $type );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( 'Content-Disposition: attachment; filename="' . $ascii . "\"; filename*=UTF-8''" . rawurlencode( $filename ) );
		header( 'X-Accel-Buffering: no' );
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === $_SERVER['REQUEST_METHOD'] ) {
			exit;
		}
		fseek( $handle, $start, SEEK_CUR );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $handle ) && ! connection_aborted() ) {
			$chunk = fread( $handle, min( 262144, $left ) );
			$left -= strlen( $chunk );
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput -- file content.
			flush();
		}
		fclose( $handle );
		exit;
	}

	/**
	 * Route that the order page asks while a copy is being prepared.
	 */
	public static function register_status() {
		register_rest_route(
			'earmark-store/v1',
			'/sales/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function ( $request ) {
					return null !== self::sale( (int) $request['id'], (string) $request['key'] );
				},
				'callback'            => static function ( $request ) {
					$sale  = self::sale( (int) $request['id'], (string) $request['key'] );
					$order = wc_get_order( $sale['order_id'] );
					return new \WP_REST_Response(
						array(
							'waiting' => Sales::is_waiting( $sale ),
							'html'    => $order ? Sales::buyer_html( $sale, $order ) : '',
						),
						200,
						array( 'Cache-Control' => 'no-store' )
					);
				},
				'args'                => array( 'key' => array( 'type' => 'string', 'required' => true ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			)
		);
	}
}
