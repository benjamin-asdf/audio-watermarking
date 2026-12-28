<?php
/**
 * Player: block, shortcode, product page.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Renders tracks with their marked preview. Works without JavaScript through the browser's own
 * audio controls; the script replaces them with a waveform.
 */
class Player {
	const BARS = 300;

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'woocommerce_before_add_to_cart_form', array( __CLASS__, 'on_product_page' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_buy' ), 25 );
	}

	/**
	 * Registers assets, shortcode and block.
	 */
	public static function register() {
		$url = plugins_url( 'assets/', EARMARK_STORE_FILE );
		wp_register_style( 'earmark-store', $url . 'store.css', array(), EARMARK_STORE_VERSION );
		wp_register_script( 'earmark-store-player', $url . 'player.js', array(), EARMARK_STORE_VERSION, true );
		wp_register_script( 'earmark-store-order', $url . 'order.js', array(), EARMARK_STORE_VERSION, true );
		wp_register_script( 'earmark-store-block', $url . 'block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render' ), EARMARK_STORE_VERSION, true );
		wp_localize_script(
			'earmark-store-player',
			'earmarkPlayer',
			array(
				/* translators: %s: track title */
				'play'     => __( 'Play %s', 'earmark-store' ),
				/* translators: %s: track title */
				'pause'    => __( 'Pause %s', 'earmark-store' ),
				/* translators: 1: position, 2: length, e.g. "0:42 of 3:10" */
				'position' => __( '%1$s of %2$s', 'earmark-store' ),
				'error'    => __( 'This preview could not be played.', 'earmark-store' ),
			)
		);
		add_shortcode( 'earmark_player', array( __CLASS__, 'shortcode' ) );
		register_block_type( EARMARK_STORE_PATH . 'blocks/player', array( 'render_callback' => array( __CLASS__, 'block' ) ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_data' ) );
	}

	/**
	 * Texts and the list of tracks for the block editor.
	 */
	public static function editor_data() {
		$choices = array();
		foreach ( self::tracks( array( 'limit' => 100 ) ) as $id ) {
			$choices[] = array(
				'id'    => $id,
				'title' => Track::title( $id ),
			);
		}
		wp_localize_script(
			'earmark-store-block',
			'earmarkBlock',
			array(
				'tracks'      => $choices,
				'title'       => __( 'Earmark player', 'earmark-store' ),
				'description' => __( 'Play your tracks and sell licences.', 'earmark-store' ),
				'which'       => __( 'Which tracks?', 'earmark-store' ),
				'help'        => __( 'Tick nothing to show your newest tracks.', 'earmark-store' ),
				'limit'       => __( 'How many of the newest tracks', 'earmark-store' ),
				'buy'         => __( 'Show licences and buy buttons', 'earmark-store' ),
				'none'        => __( 'No finished tracks yet. Add one under Earmark > Add track.', 'earmark-store' ),
			)
		);
	}

	/**
	 * Shortcode [earmark_player ids="12,15" category="lofi" limit="10" buy="no"].
	 *
	 * @param array|string $atts Attributes.
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'ids'      => '',
				'category' => '',
				'limit'    => 10,
				'buy'      => 'yes',
			),
			$atts,
			'earmark_player'
		);
		return self::html( self::tracks( $atts ), 'no' !== $atts['buy'] );
	}

	/**
	 * Block.
	 *
	 * @param array $attributes Attributes.
	 */
	public static function block( $attributes ) {
		$html = self::html( self::tracks( $attributes ), ! empty( $attributes['buy'] ) );
		return '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
	}

	/**
	 * Product ids of published tracks that are for sale.
	 *
	 * @param array $args ids (list or comma separated), category (slug), limit.
	 */
	public static function tracks( array $args ) {
		global $wpdb;
		$ids   = wp_parse_id_list( isset( $args['ids'] ) ? $args['ids'] : array() );
		$ready = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT t.product_id FROM %i t LEFT JOIN %i e ON e.product_id = t.product_id AND e.state = 'sold' WHERE t.status = 'ready' AND e.product_id IS NULL", DB::table( 'tracks' ), DB::table( 'exclusive' ) ) ) );
		$ids   = $ids ? array_values( array_intersect( $ids, $ready ) ) : $ready;
		if ( ! $ids ) {
			return array();
		}
		$query = array(
			'post_type'        => 'product',
			'post_status'      => 'publish',
			'post__in'         => $ids,
			'has_password'     => false,
			'fields'           => 'ids',
			'numberposts'      => min( 100, max( 1, isset( $args['limit'] ) ? (int) $args['limit'] : 10 ) ),
			'suppress_filters' => false,
		);
		if ( ! empty( $args['ids'] ) ) {
			$query['orderby']     = 'post__in';
			$query['numberposts'] = 100;
		}
		if ( ! empty( $args['category'] ) ) {
			$query['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery -- small set, limited by post__in.
				array(
					'taxonomy' => 'product_cat',
					'field'    => 'slug',
					'terms'    => sanitize_title( $args['category'] ),
				),
			);
		}
		return get_posts( $query );
	}

	/**
	 * Product page: waveform above the licence choice.
	 */
	public static function on_product_page() {
		global $product;
		if ( $product instanceof \WC_Product && Track::is_sellable( $product->get_id() ) ) {
			echo self::html( array( $product->get_id() ), false ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in html().
		}
	}

	/**
	 * The player.
	 *
	 * @param int[] $ids Product ids.
	 * @param bool  $buy Show licences and buy buttons.
	 */
	public static function html( array $ids, $buy ) {
		if ( ! $ids ) {
			return '';
		}
		wp_enqueue_style( 'earmark-store' );
		wp_enqueue_script( 'earmark-store-player' );
		$single = 1 === count( $ids );
		$html   = '';
		foreach ( $ids as $id ) {
			$item  = self::track_html( Track::get( $id ), $buy, $single );
			$html .= $single ? $item : "<li>$item</li>";
		}
		return $single
			? '<div class="earmark-player earmark-single">' . $html . '</div>'
			: '<ol class="earmark-player earmark-playlist" aria-label="' . esc_attr__( 'Playlist', 'earmark-store' ) . '">' . $html . '</ol>';
	}

	/**
	 * One track.
	 *
	 * @param array $track  Track row.
	 * @param bool  $buy    Show licences.
	 * @param bool  $single Licences are open instead of folded.
	 */
	private static function track_html( array $track, $buy, $single ) {
		$id       = (int) $track['product_id'];
		$title    = Track::title( $id );
		$length   = (int) round( $track['duration'] );
		$duration = sprintf( '%d:%02d', intdiv( $length, 60 ), $length % 60 );
		$link     = is_singular( 'product' ) && get_queried_object_id() === $id
			? esc_html( $title ) : '<a href="' . esc_url( get_permalink( $id ) ) . '">' . esc_html( $title ) . '</a>';
		$html     = '<div class="earmark-track" data-title="' . esc_attr( $title ) . '" data-duration="' . esc_attr( $track['duration'] ) . '" data-peaks="' . esc_attr( implode( ',', self::bars( $track['peaks'] ) ) ) . '">'
			. '<button type="button" class="earmark-play" hidden><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path class="earmark-icon-play" d="M8 5v14l11-7z"/><path class="earmark-icon-pause" d="M7 5h4v14H7zM13 5h4v14h-4z"/></svg></button>'
			. '<div class="earmark-names"><span class="earmark-title">' . $link . '</span> <span class="earmark-artist">' . esc_html( Track::artist( $track ) ) . '</span></div>'
			. '<div class="earmark-wave" role="slider" tabindex="0" hidden aria-label="' . esc_attr__( 'Position in the track', 'earmark-store' ) . '"><canvas></canvas></div>'
			. '<span class="earmark-time" hidden>' . esc_html( $duration ) . '</span>'
			. '<audio controls preload="none" src="' . esc_url( Storage::preview_url( $track['preview'] ) ) . '"></audio>'
			. '<p class="earmark-error" role="alert" hidden></p>';
		if ( $buy ) {
			$html .= self::licences_html( $id, $title, $single );
		}
		return $html . '</div>';
	}

	/**
	 * Peaks reduced to a fixed number of bars, 0 to 100.
	 *
	 * @param string $json Stored peaks.
	 */
	private static function bars( $json ) {
		$peaks = json_decode( $json, true );
		if ( ! is_array( $peaks ) || ! $peaks ) {
			return array();
		}
		$count = min( self::BARS, count( $peaks ) );
		$size  = count( $peaks ) / $count;
		$bars  = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$slice  = array_slice( $peaks, (int) floor( $i * $size ), max( 1, (int) floor( ( $i + 1 ) * $size ) - (int) floor( $i * $size ) ) );
			$bars[] = (int) round( 100 * max( $slice ) );
		}
		return $bars;
	}

	/**
	 * Licence cards with buy buttons.
	 *
	 * @param int    $product_id Product.
	 * @param string $title      Track title.
	 * @param bool   $open       Unfolded.
	 */
	private static function licences_html( $product_id, $title, $open ) {
		$cards  = '';
		$prices = array();
		foreach ( Track::variations( $product_id ) as $variation ) {
			if ( ! $variation->is_purchasable() ) {
				continue;
			}
			$licence  = Track::licence_of( $variation );
			$price    = (float) wc_get_price_to_display( $variation );
			$prices[] = $price;
			$note     = Licences::review_note( $licence );
			$label    = $price > 0 ? wp_strip_all_tags( wc_price( $price ) ) : __( 'Free', 'earmark-store' );
			$cards   .= '<li class="earmark-card"><div class="earmark-card-head"><strong>' . esc_html( $licence['name'] ) . '</strong> <span class="earmark-price">' . esc_html( html_entity_decode( $label, ENT_QUOTES, 'UTF-8' ) ) . '</span></div>'
				. Licences::points_html( $licence )
				. ( $note ? '<p class="earmark-review">' . esc_html( $note ) . '</p>' : '' )
				. '<a class="button wp-element-button earmark-buy" rel="nofollow" href="' . esc_url( add_query_arg( 'earmark_buy', $variation->get_id(), wc_get_checkout_url() ) ) . '">'
				. esc_html( $price > 0 ? __( 'Buy', 'earmark-store' ) : __( 'Get it free', 'earmark-store' ) )
				/* translators: 1: track title, 2: licence name */
				. '<span class="screen-reader-text"> ' . esc_html( sprintf( __( '“%1$s” with licence %2$s', 'earmark-store' ), $title, $licence['name'] ) ) . '</span></a></li>';
		}
		if ( ! $cards ) {
			return '';
		}
		$cards = '<ul class="earmark-cards">' . $cards . '</ul>';
		if ( $open ) {
			return $cards;
		}
		$from = html_entity_decode( wp_strip_all_tags( wc_price( min( $prices ) ) ), ENT_QUOTES, 'UTF-8' );
		/* translators: %s: lowest price */
		return '<details class="earmark-licences"><summary>' . esc_html( sprintf( __( 'Licences from %s', 'earmark-store' ), $from ) ) . '</summary>' . $cards . '</details>';
	}

	/**
	 * Buy button: puts the licence into the cart and continues at the checkout. Like WooCommerce's own
	 * add-to-cart links it changes nothing but the visitor's own cart, hence no nonce (pages are cached).
	 */
	public static function maybe_buy() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$variation_id = isset( $_GET['earmark_buy'] ) ? absint( $_GET['earmark_buy'] ) : 0;
		if ( ! $variation_id || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		$variation = wc_get_product( $variation_id );
		if ( ! $variation || ! $variation->is_type( 'variation' ) || ! Track::licence_of( $variation ) || 'publish' !== get_post_status( $variation->get_parent_id() ) || ! $variation->is_purchasable() ) {
			wc_add_notice( __( 'This track is no longer available.', 'earmark-store' ), 'error' );
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
		$in_cart = wp_list_pluck( WC()->cart->get_cart(), 'variation_id' );
		$added   = in_array( $variation_id, array_map( 'intval', $in_cart ), true )
			|| WC()->cart->add_to_cart( $variation->get_parent_id(), 1, $variation_id, $variation->get_variation_attributes() );
		wp_safe_redirect( $added ? wc_get_checkout_url() : wc_get_cart_url() );
		exit;
	}
}
