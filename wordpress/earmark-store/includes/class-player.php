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
	const BARS      = 300;
	const PLAY_ICON = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path class="earmark-icon-play" d="M8 5v14l11-7z"/><path class="earmark-icon-pause" d="M7 5h4v14H7zM13 5h4v14h-4z"/></svg>';

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_buy' ), 25 );
	}

	/**
	 * Registers assets, shortcode and block.
	 */
	public static function register() {
		$url = plugins_url( 'assets/', EARMARK_STORE_FILE );
		wp_register_style( 'earmark-store', $url . 'store.css', array(), EARMARK_STORE_VERSION );
		wp_register_script( 'earmark-store-player', $url . 'player.js', array(), EARMARK_STORE_VERSION, true );
		wp_register_script( 'earmark-store-catalogue', $url . 'catalogue.js', array( 'earmark-store-player' ), EARMARK_STORE_VERSION, true );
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
				'player'   => __( 'Player', 'earmark-store' ),
				'previous' => __( 'Previous track', 'earmark-store' ),
				'next'     => __( 'Next track', 'earmark-store' ),
				'seek'     => __( 'Position in the track', 'earmark-store' ),
				'queue'    => __( 'Queue', 'earmark-store' ),
				/* translators: %d: number of tracks */
				'found'    => __( 'Tracks found: %d', 'earmark-store' ),
			)
		);
		// Tracks are bought through licence cards instead of WooCommerce's dropdown.
		remove_action( 'woocommerce_variable_add_to_cart', 'woocommerce_variable_add_to_cart', 30 );
		add_action( 'woocommerce_variable_add_to_cart', array( __CLASS__, 'on_product_page' ), 30 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( __CLASS__, 'replace_cart_block' ), 10, 3 );

		add_filter( 'woocommerce_product_get_image_id', array( __CLASS__, 'filter_image' ), 10, 2 );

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
				'look'        => __( 'Look', 'earmark-store' ),
				'looks'       => array_merge(
					array(
						array(
							'value' => '',
							'label' => __( 'As in the store', 'earmark-store' ),
						),
					),
					array_map(
						static function ( $id, $look ) {
							return array(
								'value' => $id,
								'label' => $look['title'],
							);
						},
						array_keys( Looks::all() ),
						Looks::all()
					)
				),
				'album'       => __( 'Album or playlist', 'earmark-store' ),
				'albums'      => Modules::is_on( 'albums' ) ? Albums::choices() : array(),
				'catalogue'   => array(
					'title'       => __( 'Earmark music page', 'earmark-store' ),
					'description' => __( 'All your tracks, with albums, search and filters if they are switched on.', 'earmark-store' ),
					'perPage'     => __( 'Tracks per page', 'earmark-store' ),
				),
			)
		);
	}

	/**
	 * Shortcode [earmark_player ids="12,15" album="7" category="lofi" limit="10" buy="no" look="beats"].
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
				'album'    => 0,
				'look'     => '',
			),
			$atts,
			'earmark_player'
		);
		return self::html( self::tracks( $atts ), 'no' !== $atts['buy'], $atts['look'] );
	}

	/**
	 * Block.
	 *
	 * @param array $attributes Attributes.
	 */
	public static function block( $attributes ) {
		$html = self::html( self::tracks( $attributes ), ! empty( $attributes['buy'] ), isset( $attributes['look'] ) ? $attributes['look'] : '' );
		return '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
	}

	/**
	 * Product ids of all marked tracks that are not sold exclusively, whatever the state of the product.
	 *
	 * @return int[]
	 */
	public static function tracks_for_sale() {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT t.product_id FROM %i t LEFT JOIN %i e ON e.product_id = t.product_id AND e.state = 'sold' WHERE t.status = 'ready' AND e.product_id IS NULL", DB::table( 'tracks' ), DB::table( 'exclusive' ) ) ) );
	}

	/**
	 * Product ids of published tracks that are for sale.
	 *
	 * @param array $args ids (list or comma separated), album (id), category (slug), limit.
	 */
	public static function tracks( array $args ) {
		if ( ! empty( $args['album'] ) ) {
			return Modules::is_on( 'albums' ) ? Albums::tracks( (int) $args['album'] ) : array();
		}
		$ids   = wp_parse_id_list( isset( $args['ids'] ) ? $args['ids'] : array() );
		$ready = self::tracks_for_sale();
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
			$query['numberposts'] = 500;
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
	 * Product page: the player with its licence cards. Other variable products keep WooCommerce's form.
	 */
	public static function on_product_page() {
		global $product;
		if ( $product instanceof \WC_Product && Track::get( $product->get_id() ) ) {
			echo self::product_html( $product->get_id() ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in product_html().
		} else {
			woocommerce_variable_add_to_cart();
		}
	}

	/**
	 * The same for WooCommerce's newer block, which does not use the hook above.
	 *
	 * @param string    $html     Block.
	 * @param array     $block    Unused.
	 * @param \WP_Block $instance Block with its context.
	 */
	public static function replace_cart_block( $html, $block, $instance ) {
		$id = isset( $instance->context['postId'] ) ? (int) $instance->context['postId'] : get_the_ID();
		return $id && Track::get( $id ) ? self::product_html( $id ) : $html;
	}

	/**
	 * Player and licences of a product.
	 *
	 * @param int $product_id Product.
	 */
	private static function product_html( $product_id ) {
		return Track::is_sellable( $product_id )
			? self::html( array( $product_id ), true )
			: '<p class="earmark-unavailable">' . esc_html__( 'This track is not for sale at the moment.', 'earmark-store' ) . '</p>';
	}

	/**
	 * The player in its look: one track large, or several as a playlist.
	 *
	 * @param int[]  $ids  Product ids.
	 * @param bool   $buy  Show licences and buy buttons.
	 * @param string $look Look, '' for the store's one.
	 */
	public static function html( array $ids, $buy, $look = '' ) {
		if ( ! $ids ) {
			return '';
		}
		self::enqueue();
		$inner = 1 === count( $ids ) ? self::single_html( $ids[0], $buy ) : self::list_html( $ids, array( 'buy' => $buy ) );
		return '<div ' . Looks::attributes( $look ) . '>' . $inner . '</div>';
	}

	/**
	 * Loads styles and script on this page.
	 */
	public static function enqueue() {
		wp_enqueue_style( 'earmark-store' );
		wp_enqueue_script( 'earmark-store-player' );
	}

	/**
	 * One track with its licences unfolded.
	 *
	 * @param int  $id  Product id.
	 * @param bool $buy Show licences.
	 */
	private static function single_html( $id, $buy ) {
		$track = Track::get( $id );
		return '<div class="earmark-player earmark-single">' . self::track_html(
			$track,
			array(
				'buy'    => $buy,
				'single' => true,
			)
		) . '</div>';
	}

	/**
	 * A list of tracks that are for sale. "Play all" and the queue work on one such list.
	 *
	 * @param int[] $ids  Product ids as from tracks() or Catalogue::search().
	 * @param array $args buy (show licences), numbered (count instead of covers), label.
	 */
	public static function list_html( array $ids, array $args = array() ) {
		$rows = Track::many( $ids );
		self::prime( $ids );
		Track::assume_sellable( $ids );
		$html = '';
		foreach ( $ids as $id ) {
			if ( isset( $rows[ $id ] ) ) {
				$html .= '<li>' . self::track_html( $rows[ $id ], $args + array( 'buy' => true ) ) . '</li>';
			}
		}
		Track::assume_sellable( array() );
		$label = isset( $args['label'] ) ? $args['label'] : __( 'Playlist', 'earmark-store' );
		return '<ol class="earmark-player earmark-playlist' . ( empty( $args['numbered'] ) ? '' : ' is-numbered' ) . '" aria-label="' . esc_attr( $label ) . '">' . $html . '</ol>';
	}

	/**
	 * Loads products, variations and covers with a few queries instead of several per track.
	 *
	 * @param int[] $ids Product ids.
	 */
	private static function prime( array $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return;
		}
		_prime_post_caches( $ids );
		// phpcs:ignore WordPress.DB.PreparedSQL -- integers only.
		_prime_post_caches( array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_parent IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')' ) ), false );
		_prime_post_caches( array_filter( array_map( array( __CLASS__, 'cover_id' ), $ids ) ), false );
	}

	/**
	 * Picture of a track: its own, else the one of its album; 0 if there is none.
	 *
	 * @param int $id Product id.
	 */
	public static function cover_id( $id ) {
		$own = (int) get_post_thumbnail_id( $id );
		return $own || ! Modules::is_on( 'albums' ) ? $own : Albums::cover_of_track( $id );
	}

	/**
	 * WooCommerce shows the album's cover for a track without a picture of its own.
	 *
	 * @param int|string  $image_id Picture.
	 * @param \WC_Product $product  Product.
	 */
	public static function filter_image( $image_id, $product ) {
		return ! $image_id && $product->is_type( 'variable' ) && Modules::is_on( 'albums' ) ? Albums::cover_of_track( $product->get_id() ) : $image_id;
	}

	/**
	 * A cover as an image or as a neutral placeholder. Decorative: the title stands next to it.
	 *
	 * @param int    $attachment_id Picture, 0 for the placeholder.
	 * @param string $size          Image size.
	 * @param string $sizes         Attribute "sizes".
	 */
	public static function cover_html( $attachment_id, $size, $sizes = '' ) {
		$attributes = array_filter(
			array(
				'alt'      => '',
				'loading'  => 'lazy',
				'decoding' => 'async',
				'sizes'    => $sizes,
			),
			static function ( $value, $name ) {
				return 'sizes' !== $name || '' !== $value;
			},
			ARRAY_FILTER_USE_BOTH
		);
		$image      = $attachment_id ? wp_get_attachment_image( $attachment_id, $size, false, $attributes ) : '';
		return '<span class="earmark-cover' . ( $image ? '' : ' is-empty' ) . '" aria-hidden="true">'
			. ( $image ? $image : '<svg viewBox="0 0 24 24" focusable="false"><path d="M9 18.2a2.8 2.8 0 1 1-1.6-2.5V5.6l11-2.1v11.7a2.8 2.8 0 1 1-1.6-2.5V7.2L9 8.7z"/></svg>' ) . '</span>';
	}

	/**
	 * Length as m:ss, or h:mm:ss.
	 *
	 * @param float $seconds Seconds.
	 */
	public static function clock( $seconds ) {
		$s = (int) round( $seconds );
		return $s >= 3600 ? sprintf( '%d:%02d:%02d', intdiv( $s, 3600 ), intdiv( $s, 60 ) % 60, $s % 60 ) : sprintf( '%d:%02d', intdiv( $s, 60 ), $s % 60 );
	}

	/**
	 * One track. The same markup in every look and place; assets/store.css arranges it.
	 *
	 * @param array $track Track row.
	 * @param array $args  buy, single.
	 */
	private static function track_html( array $track, array $args ) {
		$id     = (int) $track['product_id'];
		$single = ! empty( $args['single'] );
		$title  = Track::title( $id );
		$artist = Track::artist( $track );
		$url    = get_permalink( $id );
		$link   = is_singular( 'product' ) && get_queried_object_id() === $id
			? esc_html( $title ) : '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>';
		$cover  = self::cover_id( $id );
		$small  = $cover ? wp_get_attachment_image_url( $cover, 'thumbnail' ) : '';
		$html   = '<div class="earmark-track" data-id="' . $id . '" data-title="' . esc_attr( $title ) . '" data-artist="' . esc_attr( $artist ) . '" data-url="' . esc_url( $url ) . '" data-cover="' . esc_url( $small ) . '" data-duration="' . esc_attr( $track['duration'] ) . '" data-peaks="' . esc_attr( implode( ',', self::bars( $track['peaks'] ) ) ) . '">'
			. self::cover_html( $cover, 'thumbnail' )
			. '<button type="button" class="earmark-play" hidden>' . self::PLAY_ICON . '</button>'
			. '<div class="earmark-names"><span class="earmark-title">' . $link . '</span> <span class="earmark-artist">' . esc_html( $artist ) . '</span></div>'
			. self::facts_html( $track )
			. '<div class="earmark-wave" role="slider" tabindex="0" hidden aria-label="' . esc_attr__( 'Position in the track', 'earmark-store' ) . '"><canvas></canvas></div>'
			. '<span class="earmark-time">' . esc_html( self::clock( $track['duration'] ) ) . '</span>'
			. '<audio controls preload="none" src="' . esc_url( Storage::preview_url( $track['preview'] ) ) . '"></audio>'
			. '<p class="earmark-error" role="alert" hidden></p>';
		if ( ! empty( $args['buy'] ) ) {
			$html .= self::licences_html( $id, $title, $single );
		}
		return $html . '</div>';
	}

	/**
	 * BPM, key and tags of a track, if the module is on.
	 *
	 * @param array $track Track row.
	 */
	private static function facts_html( array $track ) {
		if ( ! Modules::is_on( 'tags' ) ) {
			return '';
		}
		$html = '<span class="earmark-bpm">' . ( $track['bpm'] > 0
			/* translators: %s: number */
			? sprintf( esc_html__( '%s BPM', 'earmark-store' ), '<b>' . esc_html( round( $track['bpm'] ) ) . '</b>' ) : '' ) . '</span>'
			. '<span class="earmark-key">' . esc_html( Tags::key_label( $track['music_key'] ) ) . '</span>';
		$tags = Catalogue::tag_links( (int) $track['product_id'], 6 );
		return $html . ( $tags ? '<ul class="earmark-tags" aria-label="' . esc_attr__( 'Tags', 'earmark-store' ) . '">' . $tags . '</ul>' : '' );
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
				. '<a class="earmark-button earmark-buy" rel="nofollow" href="' . esc_url( add_query_arg( 'earmark_buy', $variation->get_id(), wc_get_checkout_url() ) ) . '">'
				. esc_html( $price > 0 ? __( 'Buy', 'earmark-store' ) : __( 'Get it free', 'earmark-store' ) )
				/* translators: 1: track title, 2: licence name */
				. '<span class="screen-reader-text"> ' . esc_html( sprintf( __( '“%1$s” with licence %2$s', 'earmark-store' ), $title, $licence['name'] ) ) . '</span></a></li>';
		}
		if ( ! $cards ) {
			return '';
		}
		$cards = '<ul class="earmark-cards">' . $cards . '</ul>';
		if ( $open ) {
			return '<div class="earmark-choose"><p class="earmark-choose-title">' . esc_html__( 'Choose your licence', 'earmark-store' ) . '</p>' . $cards
				. '<p class="earmark-promise">' . esc_html__( 'After payment you get the full track and the text of your licence. The file carries an inaudible ID that leads back to this track and its licences.', 'earmark-store' ) . '</p></div>';
		}
		$paid = array_filter( $prices );
		$from = $paid ? html_entity_decode( wp_strip_all_tags( wc_price( min( $paid ) ) ), ENT_QUOTES, 'UTF-8' ) : '';
		if ( ! $paid ) {
			$text = __( 'Free licence', 'earmark-store' );
		} elseif ( count( $paid ) < count( $prices ) ) {
			/* translators: %s: lowest price */
			$text = sprintf( __( 'Free or from %s', 'earmark-store' ), $from );
		} else {
			/* translators: %s: lowest price */
			$text = sprintf( __( 'Licences from %s', 'earmark-store' ), $from );
		}
		/* translators: %s: track title */
		return '<details class="earmark-licences"><summary>' . esc_html( $text ) . '<span class="screen-reader-text"> ' . esc_html( sprintf( __( 'for “%s”', 'earmark-store' ), $title ) ) . '</span></summary>' . $cards . '</details>';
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
