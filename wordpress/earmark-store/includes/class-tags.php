<?php
/**
 * Module "Tags and search": genre, mood, instrument, keyword, BPM and key of a track.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Tags are WordPress taxonomies on products; BPM and key are columns of the track. The search itself
 * is in Catalogue.
 */
class Tags {
	const TAXONOMIES = array(
		'genre'      => 'earmark_genre',
		'mood'       => 'earmark_mood',
		'instrument' => 'earmark_instrument',
		'keyword'    => 'earmark_keyword',
	);
	const MAX        = 20; // Per track and category.
	const MIN_BPM    = 20;
	const MAX_BPM    = 400;
	const NOTES      = array(
		'major' => array( 'C', 'Db', 'D', 'Eb', 'E', 'F', 'F#', 'G', 'Ab', 'A', 'Bb', 'B' ),
		'minor' => array( 'C', 'C#', 'D', 'Eb', 'E', 'F', 'F#', 'G', 'G#', 'A', 'Bb', 'B' ),
	);

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register' ), 9 );
		add_action( 'earmark_store_track_fields', array( __CLASS__, 'fields' ) );
		add_action( 'earmark_store_save_track', array( __CLASS__, 'save' ) );
	}

	/**
	 * Names of the categories.
	 */
	public static function labels() {
		return array(
			'genre'      => __( 'Genre', 'earmark-store' ),
			'mood'       => __( 'Mood', 'earmark-store' ),
			'instrument' => __( 'Instrument', 'earmark-store' ),
			'keyword'    => __( 'Keyword', 'earmark-store' ),
		);
	}

	/**
	 * Registers the taxonomies. They have no pages of their own; the music page filters by them.
	 */
	public static function register() {
		foreach ( self::labels() as $category => $label ) {
			register_taxonomy(
				self::TAXONOMIES[ $category ],
				'product',
				array(
					'labels'             => array(
						'name'          => $label,
						'singular_name' => $label,
						/* translators: %s: Genre, Mood, Instrument or Keyword */
						'search_items'  => sprintf( __( 'Search: %s', 'earmark-store' ), $label ),
					),
					'public'             => false,
					'show_ui'            => true, // Quick edit and bulk edit in the product list.
					'show_in_menu'       => false,
					'show_in_quick_edit' => true,
					'show_tagcloud'      => false,
					'show_admin_column'  => false,
					'meta_box_cb'        => false,
					'rewrite'            => false,
					'query_var'          => false,
					'capabilities'       => array(
						'manage_terms' => 'manage_product_terms',
						'edit_terms'   => 'edit_product_terms',
						'delete_terms' => 'delete_product_terms',
						'assign_terms' => 'assign_product_terms',
					),
				)
			);
		}
	}

	/**
	 * Understands "C# minor", "Db min", "Am"; '' if it is no key.
	 *
	 * @param mixed $input Text.
	 */
	public static function parse_key( $input ) {
		if ( ! is_string( $input ) || ! preg_match( '/^\s*([a-g])\s*([#♯b♭]?)\s*(major|maj|minor|min|m)?\s*$/iu', $input, $m ) ) {
			return '';
		}
		$scale = isset( $m[3] ) && in_array( strtolower( $m[3] ), array( 'minor', 'min', 'm' ), true ) && 'M' !== $m[3] ? 'minor' : 'major';
		$step  = array( 'C' => 0, 'D' => 2, 'E' => 4, 'F' => 5, 'G' => 7, 'A' => 9, 'B' => 11 )[ strtoupper( $m[1] ) ]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$step += in_array( $m[2], array( '#', '♯' ), true ) ? 1 : ( '' === $m[2] ? 0 : -1 );
		return self::NOTES[ $scale ][ ( $step + 12 ) % 12 ] . ' ' . $scale;
	}

	/**
	 * All keys, e.g. for a choice: stored value => shown text.
	 */
	public static function keys() {
		$keys = array();
		for ( $i = 0; $i < 12; $i++ ) {
			foreach ( self::NOTES as $scale => $notes ) {
				$keys[ $notes[ $i ] . ' ' . $scale ] = self::key_label( $notes[ $i ] . ' ' . $scale );
			}
		}
		return $keys;
	}

	/**
	 * A key as shown.
	 *
	 * @param string $key Stored key.
	 */
	public static function key_label( $key ) {
		if ( ! preg_match( '/^([A-G])([#b]?) (major|minor)$/D', $key, $m ) ) {
			return '';
		}
		$note = $m[1] . strtr( $m[2], array( '#' => '♯', 'b' => '♭' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		/* translators: %s: note, e.g. "D" */
		return sprintf( 'minor' === $m[3] ? __( '%s minor', 'earmark-store' ) : __( '%s major', 'earmark-store' ), $note );
	}

	/**
	 * A tempo between 20 and 400, else 0.
	 *
	 * @param mixed $input Number, "," or "." for decimals.
	 */
	public static function parse_bpm( $input ) {
		$bpm = is_scalar( $input ) ? round( (float) str_replace( ',', '.', (string) $input ), 1 ) : 0;
		return $bpm >= self::MIN_BPM && $bpm <= self::MAX_BPM ? $bpm : 0;
	}

	/**
	 * Splits and cleans tag names.
	 *
	 * @param mixed $input Comma separated text or list.
	 * @return string[]
	 */
	public static function parse_names( $input ) {
		$names = array();
		foreach ( is_array( $input ) ? $input : explode( ',', (string) $input ) as $name ) {
			$name = is_scalar( $name ) ? trim( mb_substr( sanitize_text_field( $name ), 0, 60 ) ) : '';
			if ( '' !== $name ) {
				$names[ mb_strtolower( $name ) ] = mb_strtoupper( mb_substr( $name, 0, 1 ) ) . mb_substr( $name, 1 );
			}
		}
		return array_slice( array_values( $names ), 0, self::MAX );
	}

	/**
	 * Tags of a track: category => names.
	 *
	 * @param int $product_id Product.
	 */
	public static function of( $product_id ) {
		$tags = array();
		foreach ( self::TAXONOMIES as $category => $taxonomy ) {
			$terms             = get_the_terms( $product_id, $taxonomy );
			$tags[ $category ] = is_array( $terms ) ? array_map( 'html_entity_decode', wp_list_pluck( $terms, 'name' ) ) : array();
		}
		return $tags;
	}

	/**
	 * Stores tags, BPM and key.
	 *
	 * @param int   $product_id Product.
	 * @param array $in         genre, mood, instrument, keyword (names), bpm, key; missing ones stay as they are.
	 * @param bool  $append     Add to the present tags.
	 */
	public static function store( $product_id, array $in, $append = false ) {
		foreach ( self::TAXONOMIES as $category => $taxonomy ) {
			if ( isset( $in[ $category ] ) ) {
				wp_set_object_terms( $product_id, self::parse_names( $in[ $category ] ), $taxonomy, $append );
			}
		}
		$columns = array();
		if ( isset( $in['bpm'] ) ) {
			$columns['bpm'] = self::parse_bpm( $in['bpm'] );
		}
		if ( isset( $in['key'] ) ) {
			$columns['music_key'] = self::parse_key( $in['key'] );
		}
		if ( $columns ) {
			DB::update( 'tracks', $columns, array( 'product_id' => $product_id ) );
		}
		Catalogue::forget();
	}

	/**
	 * Tag names to offer while typing: the vocabulary of earmark and the producer's own tags.
	 */
	public static function vocabulary() {
		$cache = get_option( 'earmark_store_vocabulary' );
		if ( ! isset( $cache['at'] ) || $cache['at'] < time() - WEEK_IN_SECONDS ) {
			$list = isset( $cache['list'] ) ? $cache['list'] : array();
			$at   = time();
			try {
				$found = Api::call( 'GET', '/api/tags', null, false );
				foreach ( array( 'genre', 'mood', 'instrument' ) as $category ) {
					$list[ $category ] = array_map( array( __CLASS__, 'parse_names' ), array_chunk( isset( $found['tags'][ $category ] ) && is_array( $found['tags'][ $category ] ) ? array_slice( $found['tags'][ $category ], 0, 500 ) : array(), self::MAX ) );
					$list[ $category ] = $list[ $category ] ? array_merge( ...$list[ $category ] ) : array();
				}
			} catch ( Api_Exception $e ) {
				$at -= WEEK_IN_SECONDS - HOUR_IN_SECONDS; // Ask again in an hour.
			}
			$cache = array( 'at' => $at, 'list' => $list ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			update_option( 'earmark_store_vocabulary', $cache, false );
		}
		$all = array();
		foreach ( self::TAXONOMIES as $category => $taxonomy ) {
			$own              = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'names', 'number' => 500 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			$names            = array_merge( isset( $cache['list'][ $category ] ) ? $cache['list'][ $category ] : array(), is_array( $own ) ? array_map( 'html_entity_decode', $own ) : array() );
			$all[ $category ] = array_values( array_intersect_key( $names, array_unique( array_map( 'mb_strtolower', $names ) ) ) );
			sort( $all[ $category ] );
		}
		return $all;
	}

	/**
	 * Script of the tag fields, with its texts.
	 */
	public static function enqueue() {
		wp_enqueue_script( 'earmark-store-tags', plugins_url( 'assets/tags.js', EARMARK_STORE_FILE ), array(), EARMARK_STORE_VERSION, true );
		wp_localize_script(
			'earmark-store-tags',
			'earmarkTags',
			array(
				'vocabulary' => self::vocabulary(),
				/* translators: %s: tag */
				'remove'     => __( 'Remove %s', 'earmark-store' ),
				'add'        => __( 'Type a tag and press Enter', 'earmark-store' ),
			)
		);
	}

	/**
	 * BPM with "half" and "double", because these are the typical errors of a measurement, and key.
	 *
	 * @param string $name Field name prefix, e.g. earmark_tags.
	 * @param string $id   Prefix for element ids.
	 * @param float  $bpm  Value, 0 for none.
	 * @param string $key  Stored key.
	 */
	public static function bpm_and_key( $name, $id, $bpm, $key ) {
		echo '<p class="earmark-field earmark-bpm-field"><label for="' . esc_attr( $id ) . '-bpm">' . esc_html__( 'BPM', 'earmark-store' ) . '</label>'
			. '<input type="number" step="0.1" min="' . (int) self::MIN_BPM . '" max="' . (int) self::MAX_BPM . '" id="' . esc_attr( $id ) . '-bpm" name="' . esc_attr( $name ) . '[bpm]" value="' . esc_attr( $bpm > 0 ? (string) (float) $bpm : '' ) . '"> '
			. '<button type="button" class="button" data-earmark-factor="0.5">' . esc_html__( 'Half', 'earmark-store' ) . '</button> '
			. '<button type="button" class="button" data-earmark-factor="2">' . esc_html__( 'Double', 'earmark-store' ) . '</button></p>'
			. '<p class="earmark-field earmark-key-field"><label for="' . esc_attr( $id ) . '-key">' . esc_html__( 'Key', 'earmark-store' ) . '</label>'
			. '<select id="' . esc_attr( $id ) . '-key" name="' . esc_attr( $name ) . '[key]"><option value="">' . esc_html__( 'Not set', 'earmark-store' ) . '</option>';
		foreach ( self::keys() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $key, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
	}

	/**
	 * Fields in the track box.
	 *
	 * @param int $product_id Product.
	 */
	public static function fields( $product_id ) {
		self::enqueue();
		$track   = Track::get( $product_id );
		$tags    = self::of( $product_id );
		$suggest = Modules::is_on( 'ai' ) ? Analysis::result( $product_id ) : null;
		echo '<div class="earmark-tagging"><h3>' . esc_html__( 'Tags', 'earmark-store' ) . '</h3><p class="description">' . esc_html__( 'Visitors find the track by these on your music page.', 'earmark-store' ) . '</p>';
		if ( Modules::is_on( 'ai' ) ) {
			Analysis::state_line( $product_id );
		}
		echo '<input type="hidden" name="earmark_tags[touched]" value="">';
		foreach ( self::labels() as $category => $label ) {
			$id = 'earmark-tags-' . $category;
			echo '<div class="earmark-field earmark-tagfield" data-category="' . esc_attr( $category ) . '"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
				. '<div><input type="text" id="' . esc_attr( $id ) . '" name="earmark_tags[' . esc_attr( $category ) . ']" value="' . esc_attr( implode( ', ', $tags[ $category ] ) ) . '" autocomplete="off">';
			if ( $suggest ) {
				Analysis::chips( $suggest, $category );
			}
			echo '</div></div>';
		}
		self::bpm_and_key( 'earmark_tags', 'earmark-tags', $track ? (float) $track['bpm'] : 0, $track ? $track['music_key'] : '' );
		if ( $suggest ) {
			Analysis::numbers( $suggest );
		}
		echo '</div>';
	}

	/**
	 * Saves them; nonce and rights are checked by the track box.
	 *
	 * @param int $product_id Product.
	 */
	public static function save( $product_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked by the caller; cleaned in store().
		$in = isset( $_POST['earmark_tags'] ) && is_array( $_POST['earmark_tags'] ) ? wp_unslash( $_POST['earmark_tags'] ) : null;
		if ( null === $in ) {
			return;
		}
		self::store( $product_id, $in );
		if ( ! empty( $in['touched'] ) && Modules::is_on( 'ai' ) ) {
			Analysis::reviewed( $product_id );
		}
	}
}
