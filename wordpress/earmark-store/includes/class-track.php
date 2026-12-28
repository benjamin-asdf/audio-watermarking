<?php
/**
 * Tracks: a WooCommerce product with a master, a mark and one variation per licence.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Track data and the variations that go with it.
 *
 * Status: new (saved, waiting), marking (background work), ready, failed, limit (waits for room in the plan).
 */
class Track {
	const ATTRIBUTE = 'licence';
	const WITHDRAWN = '_earmark_withdrawn'; // Product meta: off the market since an exclusive sale that has ended, until published again.
	const SOLD_TEXT = 'Sold exclusively. No further licences are available; licences granted earlier stay valid.'; // Public record, always English.

	/**
	 * Tracks known to be for sale while a list is drawn, id => true.
	 *
	 * @var array
	 */
	private static $sellable = array();

	/**
	 * Track row of a product, or null if the product is not a track.
	 *
	 * @param int $product_id Product.
	 */
	public static function get( $product_id ) {
		return DB::row( 'tracks', 'product_id', $product_id );
	}

	/**
	 * Rows of several tracks by product id.
	 *
	 * @param int[] $ids Products.
	 */
	public static function many( array $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL -- integers only.
		return array_column( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE product_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')', DB::table( 'tracks' ) ), ARRAY_A ), null, 'product_id' );
	}

	/**
	 * Saves two queries per variation while a list is drawn whose tracks were just selected as sellable.
	 *
	 * @param int[] $ids Products; an empty list ends it.
	 */
	public static function assume_sellable( array $ids ) {
		self::$sellable = array_fill_keys( $ids, true );
	}

	/**
	 * Hooks into WooCommerce.
	 */
	public static function hooks() {
		add_filter( 'woocommerce_variation_is_purchasable', array( __CLASS__, 'filter_purchasable' ), 10, 2 );
		add_filter( 'woocommerce_is_sold_individually', array( __CLASS__, 'filter_sold_individually' ), 10, 2 );
		add_filter( 'woocommerce_order_item_needs_processing', array( __CLASS__, 'filter_needs_processing' ), 10, 2 );
		add_filter( 'woocommerce_attribute_label', array( __CLASS__, 'filter_attribute_label' ), 10, 2 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_publish' ), 10, 3 );
		add_action( 'earmark_store_record', array( __CLASS__, 'send_record' ) );
		add_action( 'earmark_store_check_records', array( __CLASS__, 'check_records' ) );
		add_filter( 'woocommerce_product_add_to_cart_text', array( __CLASS__, 'filter_button_text' ), 10, 2 );
	}

	/**
	 * Artist shown for a track.
	 *
	 * @param array $track Track row.
	 */
	public static function artist( array $track ) {
		$artist = $track['artist'] ? $track['artist'] : Settings::get( 'artist' );
		return $artist ? $artist : self::site_name();
	}

	/**
	 * Title of the site as it reads; WordPress stores it escaped.
	 */
	public static function site_name() {
		return html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Track title.
	 *
	 * @param int $product_id Product.
	 */
	public static function title( $product_id ) {
		return html_entity_decode( wp_strip_all_tags( get_post_field( 'post_title', $product_id ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Whether every buyer of this track gets a copy with an own ID (module "Purchase IDs").
	 *
	 * @param array $track Track row.
	 */
	public static function is_personal( array $track ) {
		if ( ! Modules::is_on( 'purchase_ids' ) ) {
			return false;
		}
		return '' === $track['personal'] ? (bool) Settings::get( 'personal' ) : 'yes' === $track['personal'];
	}

	/**
	 * Whether the track can be sold right now.
	 *
	 * @param int $product_id Product.
	 */
	public static function is_sellable( $product_id ) {
		if ( isset( self::$sellable[ $product_id ] ) ) {
			return true;
		}
		$track = self::get( $product_id );
		return $track && 'ready' === $track['status'] && ! Exclusive::is_sold( $product_id );
	}

	/**
	 * Licence sold by a variation, or null.
	 *
	 * @param \WC_Product $variation Variation.
	 */
	public static function licence_of( $variation ) {
		$licence = $variation ? $variation->get_meta( '_earmark_licence' ) : null;
		return is_array( $licence ) ? $licence : null;
	}

	/**
	 * Variations of a track by licence id.
	 *
	 * @param int  $product_id Product.
	 * @param bool $all        Include switched off ones.
	 * @return \WC_Product_Variation[]
	 */
	public static function variations( $product_id, $all = false ) {
		$product = wc_get_product( $product_id );
		$found   = array();
		if ( $product && $product->is_type( 'variable' ) ) {
			$ids = $all ? get_posts(
				array(
					'post_parent' => $product_id,
					'post_type'   => 'product_variation',
					'post_status' => array( 'publish', 'private' ),
					'numberposts' => -1,
					'fields'      => 'ids',
					'orderby'     => 'menu_order',
					'order'       => 'ASC',
				)
			) : $product->get_visible_children();
			foreach ( $ids as $id ) {
				$variation = wc_get_product( $id );
				$licence   = self::licence_of( $variation );
				if ( $licence ) {
					$found[ $licence['id'] ] = $variation;
				}
			}
		}
		return $found;
	}

	/**
	 * Makes the product a variable one with exactly one active variation per chosen licence.
	 *
	 * @param int   $product_id Product.
	 * @param array $prices     Licence id => price (WooCommerce decimal string).
	 * @param array $update     Licence ids that shall move to their newest version.
	 * @return string[] Problems for the producer.
	 */
	public static function sync_variations( $product_id, array $prices, array $update = array() ) {
		$problems = array();
		$known    = Licences::all();
		$existing = self::variations( $product_id, true );
		wp_set_object_terms( $product_id, 'variable', 'product_type' );
		clean_post_cache( $product_id );
		wc_delete_product_transients( $product_id );

		$chosen = array();
		foreach ( $prices as $id => $price ) {
			$licence = isset( $existing[ $id ] ) && ! in_array( $id, $update, true )
				? self::licence_of( $existing[ $id ] ) : ( isset( $known[ $id ] ) ? $known[ $id ] : null );
			if ( ! $licence ) {
				continue;
			}
			try {
				$chosen[ $id ] = array( $licence, $price, Licences::document( $licence ) );
			} catch ( Api_Exception $e ) {
				/* translators: 1: licence name, 2: error */
				$problems[] = sprintf( __( 'The licence “%1$s” is not offered yet: %2$s', 'earmark-store' ), $licence['name'], $e->getMessage() );
			}
		}

		$labels = array();
		foreach ( $chosen as $id => list( $licence ) ) {
			$label         = str_replace( '|', '/', $licence['name'] ); // WooCommerce separates values with "|".
			$labels[ $id ] = in_array( $label, $labels, true ) ? $label . ' (' . substr( $id, 0, 8 ) . ')' : $label;
		}
		$product   = new \WC_Product_Variable( $product_id );
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Licence' );
		$attribute->set_options( array_values( $labels ) );
		$attribute->set_visible( false );
		$attribute->set_variation( true );
		$others = $product->get_attributes();
		unset( $others[ self::ATTRIBUTE ] );
		$product->set_attributes( array_merge( array( self::ATTRIBUTE => $attribute ), $others ) );
		$product->set_default_attributes( $labels ? array( self::ATTRIBUTE => reset( $labels ) ) : array() );
		$product->save();

		$position = 0;
		foreach ( $chosen as $id => list( $licence, $price, $document ) ) {
			$variation = isset( $existing[ $id ] ) ? $existing[ $id ] : new \WC_Product_Variation();
			$variation->set_parent_id( $product_id );
			$variation->set_status( 'publish' );
			$variation->set_attributes( array( self::ATTRIBUTE => $labels[ $id ] ) );
			$variation->set_regular_price( $price );
			$variation->set_virtual( true );
			$variation->set_menu_order( $position++ );
			$variation->set_description( Licences::line( $licence ) );
			$variation->update_meta_data( '_earmark_licence', $licence );
			$variation->update_meta_data( '_earmark_document', $document );
			$variation->save();
		}
		foreach ( array_diff_key( $existing, $chosen ) as $variation ) {
			$variation->set_status( 'private' ); // Switched off; orders keep pointing to it.
			$variation->save();
		}
		\WC_Product_Variable::sync( $product_id );
		wc_delete_product_transients( $product_id );
		return $problems;
	}

	/**
	 * Uses a finished upload as the new master. The old files stay while a sale needs them.
	 *
	 * @param int    $product_id Product.
	 * @param string $master     Storage name in masters/.
	 * @param string $name       Original file name.
	 */
	public static function set_master( $product_id, $master, $name ) {
		$old = self::get( $product_id );
		DB::update(
			'tracks',
			array(
				'status'        => 'new',
				'work_id'       => '', // A new recording is a new work; earlier sales keep the old one.
				'record_sha256' => '',
				'master'        => $master,
				'master_name'   => $name,
				'marked'        => '',
				'preview'       => '',
				'peaks'         => '',
				'duration'      => 0,
				'job_id'        => '',
				'attempts'      => 0,
				'error'         => '',
				'locked_until'  => 0,
			),
			array( 'product_id' => $product_id )
		);
		if ( $old ) {
			if ( $old['job_id'] ) { // An open job counts against earmark's limit until it is deleted.
				as_schedule_single_action( time(), 'earmark_store_drop_job', array( $old['job_id'] ), Marking::GROUP );
			}
			Analysis::forget( $product_id );
			Storage::release( $old['master'] );
			Storage::release( $old['marked'] );
			Storage::delete_preview( $old['preview'] );
		}
	}

	/**
	 * Creates the row if the product is not a track yet.
	 *
	 * @param int $product_id Product.
	 */
	public static function create( $product_id ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (product_id, peaks, error, updated_at) VALUES (%d, '', '', %d)",
				DB::table( 'tracks' ),
				$product_id,
				time()
			)
		);
	}

	/**
	 * The public earmark record of a track. After an exclusive sale it offers nothing any more; if that
	 * sale has ended, this stays so until the producer publishes the track again.
	 *
	 * @param array $track Track row.
	 */
	public static function record( array $track ) {
		$id       = $track['product_id'];
		$sold     = Exclusive::is_sold( $id ) || ( 'publish' !== get_post_status( $id ) && get_post_meta( $id, self::WITHDRAWN, true ) );
		$licences = $sold ? array() : array_values( array_filter( array_map( array( __CLASS__, 'licence_of' ), self::variations( $track['product_id'] ) ) ) );
		$page     = add_query_arg(
			array(
				'post_type' => 'product',
				'p'         => $track['product_id'],
			),
			home_url( '/' )
		);
		$record   = array(
			'artist' => mb_substr( self::artist( $track ), 0, 200 ),
			'title'  => mb_substr( self::title( $track['product_id'] ), 0, 300 ),
			'links'  => array( $page ),
		);
		if ( $track['isrc'] ) {
			$record['isrc'] = $track['isrc'];
		}
		if ( Settings::get( 'contact' ) ) {
			$record['contact'] = mb_substr( Settings::get( 'contact' ), 0, 300 );
		}
		$offered = array();
		foreach ( array_slice( $licences, 0, 20 ) as $licence ) { // earmark takes at most 20.
			$offered[] = array(
				'id'      => $licence['id'],
				'version' => $licence['version'],
			);
		}
		if ( $sold ) {
			$record['license'] = self::SOLD_TEXT;
		} elseif ( $offered ) { // Always as a list, also for one: "licence" would say that it was granted.
			$record['licences'] = $offered;
		}
		return $record;
	}

	/**
	 * Fingerprint of a record, to notice changes.
	 *
	 * @param array $record Record.
	 */
	public static function record_hash( array $record ) {
		return hash( 'sha256', wp_json_encode( $record ) );
	}

	/**
	 * Background: updates the public record after an edit.
	 *
	 * @param int $product_id Product.
	 * @throws Api_Exception Shown in the scheduled actions list; the next save or daily run repeats it.
	 */
	public static function send_record( $product_id ) {
		$track = self::get( $product_id );
		if ( ! $track || ! $track['work_id'] || 'ready' !== $track['status'] ) {
			return;
		}
		$record = self::record( $track );
		$hash   = self::record_hash( $record );
		if ( $hash !== $track['record_sha256'] ) {
			Api::call( 'PUT', '/api/works/' . $track['work_id'], $record );
			DB::update(
				'tracks',
				array( 'record_sha256' => $hash ),
				array(
					'product_id' => $product_id,
					'work_id'    => $track['work_id'],
				)
			);
		}
	}

	/**
	 * Background: finds public records that no longer match the track, 50 tracks at a time.
	 *
	 * @param int $after Continue after this product.
	 */
	public static function check_records( $after = 0 ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT product_id FROM %i WHERE status = 'ready' AND product_id > %d ORDER BY product_id LIMIT 50", DB::table( 'tracks' ), $after ) );
		foreach ( $ids as $id ) {
			$track = self::get( $id );
			if ( $track && self::record_hash( self::record( $track ) ) !== $track['record_sha256'] ) {
				Marking::schedule_hook( 'earmark_store_record', $id );
			}
		}
		if ( 50 === count( $ids ) ) {
			as_enqueue_async_action( 'earmark_store_check_records', array( (int) end( $ids ) ), Marking::GROUP );
		}
	}

	/**
	 * After the exclusive sale: the track leaves the store.
	 *
	 * @param int $product_id Product.
	 */
	public static function retire( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( $product ) {
			$product->set_status( 'private' );
			$product->save();
		}
	}

	/**
	 * An exclusive sale has ended. The public record offers licences again when the track is published.
	 *
	 * @param int $product_id Product.
	 */
	public static function withdraw( $product_id ) {
		update_post_meta( $product_id, self::WITHDRAWN, 1 );
		Marking::schedule_hook( 'earmark_store_record', $product_id );
	}

	/**
	 * Published (again).
	 *
	 * @param string   $status New status.
	 * @param string   $before Old status.
	 * @param \WP_Post $post   Post.
	 */
	public static function on_publish( $status, $before, $post ) {
		if ( 'publish' === $status && 'publish' !== $before && 'product' === $post->post_type && delete_post_meta( $post->ID, self::WITHDRAWN ) ) {
			Marking::schedule_hook( 'earmark_store_record', $post->ID );
		}
	}

	/**
	 * Product deleted for good: removes its files, except those that buyers still download.
	 *
	 * @param int $post_id Post.
	 */
	public static function on_delete( $post_id ) {
		global $wpdb;
		if ( 'product' !== get_post_type( $post_id ) ) {
			return;
		}
		$track = self::get( $post_id );
		if ( $track ) {
			$wpdb->delete( DB::table( 'tracks' ), array( 'product_id' => $post_id ) );
			Analysis::forget( $post_id );
			Storage::release( $track['master'] );
			Storage::release( $track['marked'] );
			Storage::delete_preview( $track['preview'] );
		}
	}

	/**
	 * Only finished tracks are for sale, and nothing after an exclusive sale.
	 *
	 * @param bool        $purchasable Current value.
	 * @param \WC_Product $variation   Variation.
	 */
	public static function filter_purchasable( $purchasable, $variation ) {
		if ( ! $purchasable || ! self::licence_of( $variation ) ) {
			return $purchasable;
		}
		return self::is_sellable( $variation->get_parent_id() ) && Storage::exists( $variation->get_meta( '_earmark_document' ) );
	}

	/**
	 * One licence per order line.
	 *
	 * @param bool        $individually Current value.
	 * @param \WC_Product $product      Product.
	 */
	public static function filter_sold_individually( $individually, $product ) {
		return $individually || ( $product->is_type( 'variation' ) ? (bool) self::licence_of( $product ) : $product->is_type( 'variable' ) && self::get( $product->get_id() ) );
	}

	/**
	 * Paid orders with nothing but licences are complete at once.
	 *
	 * @param bool        $needs   Current value.
	 * @param \WC_Product $product Product.
	 */
	public static function filter_needs_processing( $needs, $product ) {
		return $needs && ! self::licence_of( $product );
	}

	/**
	 * Button in WooCommerce's own product lists.
	 *
	 * @param string      $text    Text.
	 * @param \WC_Product $product Product.
	 */
	public static function filter_button_text( $text, $product ) {
		return $product->is_type( 'variable' ) && self::get( $product->get_id() ) ? __( 'Listen and choose a licence', 'earmark-store' ) : $text;
	}

	/**
	 * Translates the attribute name.
	 *
	 * @param string $label Label.
	 * @param string $name  Attribute name.
	 */
	public static function filter_attribute_label( $label, $name ) {
		return in_array( $name, array( 'Licence', self::ATTRIBUTE ), true ) ? __( 'Licence', 'earmark-store' ) : $label;
	}
}
