<?php
/**
 * The music page: all tracks, with albums, search and filters if these modules are on.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Every state of the page has its own address (parameters em_…), so it works without JavaScript and
 * can be shared. assets/catalogue.js fetches the same addresses and swaps the parts of the page.
 */
class Catalogue {
	const PER_PAGE = 25;

	/**
	 * All tracks for sale with what can be searched; loaded once per request.
	 *
	 * @var array|null
	 */
	private static $index = null;

	/**
	 * Title of the page, if our own template shows it inside the look.
	 *
	 * @var string
	 */
	public static $heading = '';

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register' ), 11 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_partial' ), 99 ); // After plugins that protect pages.
		add_filter( 'template_include', array( __CLASS__, 'template' ), 90 );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
	}

	/**
	 * Block and shortcode.
	 */
	public static function register() {
		add_shortcode( 'earmark_catalogue', array( __CLASS__, 'shortcode' ) );
		register_block_type( EARMARK_STORE_PATH . 'blocks/catalogue', array( 'render_callback' => array( __CLASS__, 'block' ) ) );
	}

	/**
	 * Shortcode [earmark_catalogue look="beats" per_page="25"].
	 *
	 * @param array|string $atts Attributes.
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'look'     => '',
				'per_page' => self::PER_PAGE,
			),
			$atts,
			'earmark_catalogue'
		);
		return self::html( $atts );
	}

	/**
	 * Block.
	 *
	 * @param array $attributes Attributes.
	 */
	public static function block( $attributes ) {
		$html = self::html(
			array(
				'look'     => isset( $attributes['look'] ) ? $attributes['look'] : '',
				'per_page' => isset( $attributes['perPage'] ) ? $attributes['perPage'] : self::PER_PAGE,
			)
		);
		return self::$heading ? $html : '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
	}

	/**
	 * Address of the music page, '' if there is none.
	 */
	public static function page_url() {
		$id = (int) Settings::get( 'music_page' );
		return $id && 'publish' === get_post_status( $id ) ? (string) get_permalink( $id ) : '';
	}

	/**
	 * Creates the music page.
	 */
	public static function create_page() {
		if ( self::page_url() || ! current_user_can( 'publish_pages' ) ) {
			return;
		}
		$id = wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_title'     => __( 'Music', 'earmark-store' ),
				'post_content'   => '<!-- wp:earmark-store/catalogue {"align":"full"} /-->',
				'comment_status' => 'closed',
			)
		);
		if ( $id && ! is_wp_error( $id ) ) {
			Settings::save( array( 'music_page' => $id ) );
			Admin::flash( __( 'Your music page is ready.', 'earmark-store' ) );
		}
	}

	/* ---- Address and parameters ---- */

	/**
	 * Reads the parameters of the address.
	 */
	public static function params() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a search, changes nothing.
		$tags = Modules::is_on( 'tags' );
		$read = static function ( $name ) use ( $tags ) {
			return ( $tags || 'page' === $name ) && isset( $_GET[ "em_$name" ] ) && is_string( $_GET[ "em_$name" ] ) ? sanitize_text_field( wp_unslash( $_GET[ "em_$name" ] ) ) : '';
		};
		// phpcs:enable
		$params = array(
			'q'       => mb_substr( $read( 'q' ), 0, 100 ),
			'bpm_min' => absint( $read( 'bpm_min' ) ),
			'bpm_max' => absint( $read( 'bpm_max' ) ),
			'key'     => Tags::parse_key( $read( 'key' ) ),
			'sort'    => in_array( $read( 'sort' ), array( 'title', 'bpm' ), true ) ? $read( 'sort' ) : '',
			'page'    => max( 1, absint( $read( 'page' ) ) ),
		);
		foreach ( array_keys( Tags::TAXONOMIES ) as $category ) {
			$slugs               = array_filter( array_map( 'sanitize_title', array_slice( explode( ',', $read( $category ) ), 0, 10 ) ) );
			$params[ $category ] = array_values( array_unique( $slugs ) );
		}
		return $params;
	}

	/**
	 * Whether anything narrows the list.
	 *
	 * @param array $params Parameters.
	 */
	private static function is_filtered( array $params ) {
		unset( $params['sort'], $params['page'] );
		return (bool) array_filter( $params );
	}

	/**
	 * Address of a state of a page.
	 *
	 * @param string $base   Address without parameters.
	 * @param array  $params Parameters.
	 */
	public static function url( $base, array $params ) {
		$query = array();
		foreach ( $params as $name => $value ) {
			$value = is_array( $value ) ? implode( ',', $value ) : (string) $value;
			if ( '' !== $value && '0' !== $value && ! ( 'page' === $name && '1' === $value ) ) {
				$query[ "em_$name" ] = rawurlencode( $value );
			}
		}
		return add_query_arg( $query, $base );
	}

	/**
	 * Address of the page being shown, without our parameters.
	 */
	private static function base() {
		if ( is_singular() ) {
			return (string) get_permalink( get_queried_object_id() );
		}
		$url = self::page_url();
		return $url ? $url : home_url( '/' );
	}

	/**
	 * Tags of a track as links that show similar tracks; plain text if there is no page for it.
	 *
	 * @param int $product_id Product.
	 * @param int $limit      At most so many.
	 */
	public static function tag_links( $product_id, $limit ) {
		static $base = null;
		if ( null === $base ) {
			$base = self::page_url();
		}
		$html = '';
		foreach ( Tags::TAXONOMIES as $category => $taxonomy ) {
			$terms = get_the_terms( $product_id, $taxonomy );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( 0 === $limit-- ) {
					return $html;
				}
				$name  = esc_html( html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) );
				$html .= '<li>' . ( $base ? '<a rel="nofollow" data-earmark-filter href="' . esc_url( self::url( $base, array( $category => array( $term->slug ) ) ) ) . '">' . $name . '</a>' : $name ) . '</li> ';
			}
		}
		return $html;
	}

	/* ---- Search ---- */

	/**
	 * Forgets the loaded index after a change in the same request.
	 */
	public static function forget() {
		self::$index = null;
	}

	/**
	 * All tracks for sale, newest first, with their tags: two queries whatever the number of tracks.
	 * Nothing is cached between requests, so there is nothing to be outdated.
	 */
	private static function index() {
		global $wpdb;
		if ( null !== self::$index ) {
			return self::$index;
		}
		$tracks = array();
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.product_id, p.post_title, t.artist, t.bpm, t.music_key FROM %i t JOIN {$wpdb->posts} p ON p.ID = t.product_id
				LEFT JOIN %i e ON e.product_id = t.product_id AND e.state = 'sold'
				WHERE t.status = 'ready' AND p.post_type = 'product' AND p.post_status = 'publish' AND p.post_password = '' AND e.product_id IS NULL
				ORDER BY p.post_date DESC, p.ID DESC",
				DB::table( 'tracks' ),
				DB::table( 'exclusive' )
			),
			ARRAY_N
		);
		foreach ( $rows as $row ) {
			$tracks[ (int) $row[0] ] = array( html_entity_decode( $row[1], ENT_QUOTES, 'UTF-8' ), $row[2], (float) $row[3], $row[4], array() );
		}
		$terms = array();
		if ( Modules::is_on( 'tags' ) ) {
			$categories = array_flip( Tags::TAXONOMIES );
			$names      = "'" . implode( "', '", Tags::TAXONOMIES ) . "'";
			// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- fixed names.
			foreach ( $wpdb->get_results( "SELECT x.term_taxonomy_id, x.taxonomy, t.slug, t.name FROM {$wpdb->term_taxonomy} x JOIN {$wpdb->terms} t ON t.term_id = x.term_id WHERE x.taxonomy IN ($names)", ARRAY_N ) as $row ) {
				$terms[ (int) $row[0] ] = array( $categories[ $row[1] ], $row[2], html_entity_decode( $row[3], ENT_QUOTES, 'UTF-8' ) );
			}
			if ( $terms ) {
				foreach ( $wpdb->get_results( "SELECT object_id, term_taxonomy_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN (" . implode( ',', array_keys( $terms ) ) . ')', ARRAY_N ) as $row ) {
					if ( isset( $tracks[ $row[0] ] ) ) {
						$tracks[ $row[0] ][4][ $row[1] ] = true;
					}
				}
			}
			// phpcs:enable
		}
		self::$index = array( $tracks, $terms );
		return self::$index;
	}

	/**
	 * Lower case without accents, for comparing.
	 *
	 * @param string $text Text.
	 */
	private static function fold( $text ) {
		return mb_strtolower( remove_accents( $text ) );
	}

	/**
	 * Finds tracks. Everything given has to fit (AND); words are found in title, artist, tags, key and albums.
	 *
	 * @param array      $params Parameters.
	 * @param int[]|null $scope  Only these products, in this order (an album); null for all.
	 * @return array ids, facets (category => slug => [name, count]), keys (key => count).
	 */
	public static function search( array $params, $scope = null ) {
		list( $tracks, $terms ) = self::index();
		if ( null !== $scope ) {
			$picked = array();
			foreach ( $scope as $id ) {
				if ( isset( $tracks[ $id ] ) ) {
					$picked[ $id ] = $tracks[ $id ];
				}
			}
			$tracks = $picked;
		}
		$wanted = array();
		if ( Modules::is_on( 'tags' ) ) {
			foreach ( $terms as $term_id => list( $category, $slug ) ) {
				if ( in_array( $slug, $params[ $category ], true ) ) {
					$wanted[] = $term_id;
				}
			}
			$asked = array_sum( array_map( 'count', array_intersect_key( $params, Tags::TAXONOMIES ) ) );
			if ( count( $wanted ) < $asked ) {
				$tracks = array(); // A tag that does not exist.
			}
			$words  = array_slice( array_filter( preg_split( '/[\s,]+/u', self::fold( $params['q'] ) ) ), 0, 8 );
			$albums = $words && Modules::is_on( 'albums' ) ? Albums::titles_by_track() : array();
			$names  = $words ? array_map( array( __CLASS__, 'fold' ), array_column( $terms, 2 ) ) : array();
			$names  = $names ? array_combine( array_keys( $terms ), $names ) : array();
			$own    = $words ? Settings::get( 'artist' ) : '';
			foreach ( $tracks as $id => $track ) {
				$ok = ( ! $params['bpm_min'] || $track[2] >= $params['bpm_min'] - 0.5 )
					&& ( ! $params['bpm_max'] || ( $track[2] > 0 && $track[2] <= $params['bpm_max'] + 0.5 ) )
					&& ( '' === $params['key'] || $track[3] === $params['key'] );
				foreach ( $ok ? $wanted : array() as $term_id ) {
					$ok = $ok && isset( $track[4][ $term_id ] );
				}
				if ( $ok && $words ) {
					$text = self::fold( $track[0] . ' ' . ( $track[1] ? $track[1] : $own ) . ' ' . $track[3] . ' ' . ( isset( $albums[ $id ] ) ? $albums[ $id ] : '' ) )
						. ' ' . implode( ' ', array_intersect_key( $names, $track[4] ) );
					foreach ( $words as $word ) {
						$ok = $ok && false !== strpos( $text, $word );
					}
				}
				if ( ! $ok ) {
					unset( $tracks[ $id ] );
				}
			}
		}
		$counts = array();
		$keys   = array();
		foreach ( $tracks as $track ) {
			foreach ( $track[4] as $term_id => $unused ) {
				$counts[ $term_id ] = isset( $counts[ $term_id ] ) ? $counts[ $term_id ] + 1 : 1;
			}
			if ( $track[3] ) {
				$keys[ $track[3] ] = isset( $keys[ $track[3] ] ) ? $keys[ $track[3] ] + 1 : 1;
			}
		}
		$facets = array_fill_keys( array_keys( Tags::TAXONOMIES ), array() );
		foreach ( $terms as $term_id => list( $category, $slug, $name ) ) {
			$chosen = in_array( $slug, $params[ $category ], true );
			if ( isset( $counts[ $term_id ] ) || $chosen ) {
				$facets[ $category ][ $slug ] = array( $name, isset( $counts[ $term_id ] ) ? $counts[ $term_id ] : 0 );
			}
		}
		foreach ( $facets as &$list ) {
			uasort(
				$list,
				static function ( $a, $b ) {
					return strnatcasecmp( $a[0], $b[0] );
				}
			);
		}
		unset( $list );
		if ( 'title' === $params['sort'] ) {
			uasort(
				$tracks,
				static function ( $a, $b ) {
					return strnatcasecmp( $a[0], $b[0] );
				}
			);
		} elseif ( 'bpm' === $params['sort'] ) {
			uasort(
				$tracks,
				static function ( $a, $b ) { // Tracks without BPM last.
					return ( $a[2] ? $a[2] : 999 ) <=> ( $b[2] ? $b[2] : 999 );
				}
			);
		}
		return array(
			'ids'    => array_keys( $tracks ),
			'facets' => $facets,
			'keys'   => $keys,
		);
	}

	/* ---- HTML ---- */

	/**
	 * The music page.
	 *
	 * @param array $args look, per_page.
	 */
	public static function html( array $args = array() ) {
		$look     = Looks::pick( isset( $args['look'] ) ? (string) $args['look'] : '' );
		$per_page = min( 100, max( 5, isset( $args['per_page'] ) ? (int) $args['per_page'] : self::PER_PAGE ) );
		$albums   = Modules::is_on( 'albums' );
		$params   = self::params();
		$found    = self::search( $params );
		if ( ! $found['ids'] && ! self::is_filtered( $params ) ) {
			return self::$heading ? '<div ' . Looks::attributes( $look ) . '>' . self::heading_html() . '<p>' . esc_html__( 'There is no music here yet.', 'earmark-store' ) . '</p></div>' : '';
		}
		Player::enqueue();
		wp_enqueue_script( 'earmark-store-catalogue' );
		if ( 'artist' === $look ) {
			return self::artist_html( $found, $params, $per_page );
		}
		$tags = Modules::is_on( 'tags' );
		$html = '<div ' . Looks::attributes( $look, 'earmark-catalogue' . ( $tags ? ' has-filters' : '' ) ) . '>'
			. self::top_html( $params, 'tracks' ) . '<div class="earmark-layout">';
		if ( $tags ) {
			$html .= '<details class="earmark-filters" open><summary>' . esc_html__( 'Filters', 'earmark-store' ) . '</summary><div data-earmark-part="filters">' . self::filters_html( $found, $params ) . '</div></details>'
				. wp_get_inline_script_tag( 'if(document.currentScript.parentNode.clientWidth<820)document.currentScript.previousElementSibling.open=false;' );
		}
		$rows = '';
		if ( $albums && ! self::is_filtered( $params ) && 1 === $params['page'] ) {
			$rows = Albums::row_html( 'album', __( 'Albums', 'earmark-store' ) ) . Albums::row_html( 'playlist', __( 'Playlists', 'earmark-store' ) );
		} elseif ( $albums && '' !== $params['q'] ) {
			$rows = Albums::matches_html( $params['q'] );
		}
		return $html . '<div class="earmark-main" data-earmark-part="results">' . $rows . self::results_html( $found, $params, $per_page, __( 'Tracks', 'earmark-store' ) ) . '</div></div></div>';
	}

	/**
	 * Look "Artist": the newest album large with its tracks, then the other albums, or simply all tracks.
	 *
	 * @param array $found    Result of search().
	 * @param array $params   Parameters.
	 * @param int   $per_page Tracks per page.
	 */
	private static function artist_html( array $found, array $params, $per_page ) {
		$html   = '<div ' . Looks::attributes( 'artist', 'earmark-catalogue' ) . '>' . self::heading_html();
		$newest = Modules::is_on( 'albums' ) && 1 === $params['page'] && ! self::is_filtered( $params ) ? Albums::newest() : 0;
		$html  .= '<div class="earmark-main" data-earmark-part="results">';
		if ( $newest ) {
			$html .= Albums::hero_html( $newest, 2 ) . Player::list_html( Albums::tracks( $newest ), array( 'numbered' => true, 'label' => get_the_title( $newest ) ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
				. Albums::row_html( 'album', __( 'More albums', 'earmark-store' ), $newest ) . Albums::row_html( 'playlist', __( 'Playlists', 'earmark-store' ) );
		}
		return $html . self::results_html( $found, $params, $per_page, __( 'All tracks', 'earmark-store' ) ) . '</div></div>';
	}

	/**
	 * Title of the page, if our template asked for it.
	 */
	private static function heading_html() {
		return self::$heading ? '<h1 class="earmark-heading">' . esc_html( self::$heading ) . '</h1>' : '';
	}

	/**
	 * Title, ways to tracks and albums, search field.
	 *
	 * @param array  $params Parameters.
	 * @param string $here   tracks, album or playlist: what this page shows.
	 */
	public static function top_html( array $params, $here ) {
		$music = self::page_url();
		$html  = '<div class="earmark-top">' . self::heading_html();
		if ( Modules::is_on( 'albums' ) ) {
			$links = array_filter(
				array(
					'tracks'   => array( $music, __( 'Tracks', 'earmark-store' ) ),
					'album'    => array( Albums::archive_url( 'album' ), __( 'Albums', 'earmark-store' ) ),
					'playlist' => array( Albums::archive_url( 'playlist' ), __( 'Playlists', 'earmark-store' ) ),
				),
				static function ( $link ) {
					return (bool) $link[0];
				}
			);
			if ( count( $links ) > 1 ) {
				$html .= '<nav class="earmark-nav" aria-label="' . esc_attr__( 'Music', 'earmark-store' ) . '"><ul>';
				foreach ( $links as $id => list( $url, $text ) ) {
					$html .= '<li><a href="' . esc_url( $url ) . '"' . ( $id === $here ? ' aria-current="page"' : '' ) . '>' . esc_html( $text ) . '</a></li>';
				}
				$html .= '</ul></nav>';
			}
		}
		if ( Modules::is_on( 'tags' ) && ( 'tracks' === $here || $music ) ) {
			$html .= self::form_html( 'tracks' === $here ? self::base() : $music, $params, true );
		}
		return $html . '</div>';
	}

	/**
	 * The search form. Fields elsewhere on the page belong to it through their "form" attribute.
	 *
	 * @param string $base   Address of the page that shows the result.
	 * @param array  $params Parameters.
	 * @param bool   $search With the text field.
	 */
	private static function form_html( $base, array $params, $search ) {
		$parts = explode( '?', $base, 2 );
		$html  = '<form class="earmark-search" id="earmark-search" role="search" method="get" action="' . esc_url( $parts[0] ) . '">';
		if ( isset( $parts[1] ) ) { // Sites without readable addresses, e.g. ?page_id=7.
			parse_str( $parts[1], $fixed );
			foreach ( $fixed as $name => $value ) {
				$html .= is_string( $value ) ? '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">' : '';
			}
		}
		$html .= '<span data-earmark-part="chosen" hidden>';
		foreach ( array_keys( Tags::TAXONOMIES ) as $category ) {
			$html .= $params[ $category ] ? '<input type="hidden" name="em_' . $category . '" value="' . esc_attr( implode( ',', $params[ $category ] ) ) . '">' : '';
		}
		$html .= '</span>';
		if ( $search ) {
			$html .= '<label for="earmark-q" class="screen-reader-text">' . esc_html__( 'Search tracks', 'earmark-store' ) . '</label>'
				. '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M10.5 4a6.5 6.5 0 0 1 5.2 10.4l4.4 4.5-1.4 1.4-4.5-4.4A6.5 6.5 0 1 1 10.5 4m0 2a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9"/></svg>'
				. '<input type="search" id="earmark-q" name="em_q" maxlength="100" value="' . esc_attr( $params['q'] ) . '" placeholder="' . esc_attr__( 'Title, mood, instrument …', 'earmark-store' ) . '">'
				. '<button type="submit" class="earmark-button">' . esc_html__( 'Search', 'earmark-store' ) . '</button>';
		}
		return $html . '</form>';
	}

	/**
	 * A tag that switches itself on or off.
	 *
	 * @param string $base     Address.
	 * @param array  $params   Parameters.
	 * @param string $category Category.
	 * @param string $slug     Tag.
	 * @param string $name     Its name.
	 * @param int    $count    Tracks it leaves.
	 */
	private static function toggle_html( $base, array $params, $category, $slug, $name, $count ) {
		$on                  = in_array( $slug, $params[ $category ], true );
		$params[ $category ] = $on ? array_diff( $params[ $category ], array( $slug ) ) : array_merge( $params[ $category ], array( $slug ) );
		$params['page']      = 1;
		return '<li><a rel="nofollow" data-earmark-filter="' . esc_attr( "$category/$slug" ) . '" href="' . esc_url( self::url( $base, $params ) ) . '"' . ( $on ? ' aria-current="true"' : '' ) . '>'
			. esc_html( $name ) . ' <span class="earmark-count">' . (int) $count . '</span>'
			. ( $on ? '<span class="screen-reader-text"> ' . esc_html__( 'chosen, remove', 'earmark-store' ) . '</span>' : '' ) . '</a></li>';
	}

	/**
	 * Filters: tags by category, BPM and key.
	 *
	 * @param array $found  Result of search().
	 * @param array $params Parameters.
	 */
	private static function filters_html( array $found, array $params ) {
		$base = self::base();
		$html = '';
		foreach ( Tags::labels() as $category => $label ) {
			$facet = $found['facets'][ $category ];
			if ( ! $facet ) {
				continue;
			}
			// The 24 most frequent tags at once, the others behind "More"; chosen ones always.
			$counts = array_column( $facet, 1 );
			rsort( $counts );
			$least = count( $counts ) > 30 ? $counts[23] : 0;
			$first = '';
			$more  = '';
			$shown = 0;
			foreach ( $facet as $slug => list( $name, $count ) ) {
				$item = self::toggle_html( $base, $params, $category, (string) $slug, $name, $count );
				if ( ( $count >= $least && $shown < 30 ) || in_array( (string) $slug, $params[ $category ], true ) ) {
					$first .= $item;
					++$shown;
				} else {
					$more .= $item;
				}
			}
			$html .= '<details class="earmark-group" open><summary>' . esc_html( $label ) . '</summary><ul class="earmark-toggles">' . $first . '</ul>'
				. ( $more ? '<details class="earmark-more"><summary>' . esc_html__( 'More', 'earmark-store' ) . '</summary><ul class="earmark-toggles">' . $more . '</ul></details>' : '' ) . '</details>';
		}
		$html .= '<div class="earmark-group earmark-numbers"><fieldset><legend>' . esc_html__( 'BPM', 'earmark-store' ) . '</legend>';
		foreach ( array( 'bpm_min' => __( 'from', 'earmark-store' ), 'bpm_max' => __( 'to', 'earmark-store' ) ) as $name => $label ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			$html .= '<label>' . esc_html( $label ) . ' <input form="earmark-search" type="number" inputmode="numeric" min="0" max="400" id="earmark-' . $name . '" name="em_' . $name . '" value="' . esc_attr( $params[ $name ] ? $params[ $name ] : '' ) . '"></label> ';
		}
		$html .= '</fieldset><p><label for="earmark-key">' . esc_html__( 'Key', 'earmark-store' ) . '</label> <select form="earmark-search" id="earmark-key" name="em_key"><option value="">' . esc_html__( 'Any', 'earmark-store' ) . '</option>';
		foreach ( Tags::keys() as $key => $label ) {
			if ( isset( $found['keys'][ $key ] ) || $key === $params['key'] ) {
				$html .= '<option value="' . esc_attr( $key ) . '"' . selected( $key, $params['key'], false ) . '>' . esc_html( $label . ' (' . ( isset( $found['keys'][ $key ] ) ? $found['keys'][ $key ] : 0 ) . ')' ) . '</option>';
			}
		}
		return $html . '</select></p><p><button type="submit" form="earmark-search" class="earmark-button earmark-apply">' . esc_html__( 'Apply', 'earmark-store' ) . '</button></p></div>';
	}

	/**
	 * What is chosen, each with a way to remove it.
	 *
	 * @param array $found  Result of search().
	 * @param array $params Parameters.
	 */
	private static function chosen_html( array $found, array $params ) {
		if ( ! self::is_filtered( $params ) ) {
			return '';
		}
		$base  = self::base();
		$first = array( 'page' => 1 ) + $params;
		$items = array();
		foreach ( Tags::TAXONOMIES as $category => $taxonomy ) {
			foreach ( $params[ $category ] as $slug ) {
				$name    = isset( $found['facets'][ $category ][ $slug ] ) ? $found['facets'][ $category ][ $slug ][0] : $slug;
				$items[] = array( $name, array( $category => array_diff( $params[ $category ], array( $slug ) ) ) + $first );
			}
		}
		if ( $params['bpm_min'] || $params['bpm_max'] ) {
			if ( ! $params['bpm_max'] ) {
				/* translators: %d: number */
				$name = sprintf( __( 'from %d BPM', 'earmark-store' ), $params['bpm_min'] );
			} elseif ( ! $params['bpm_min'] ) {
				/* translators: %d: number */
				$name = sprintf( __( 'up to %d BPM', 'earmark-store' ), $params['bpm_max'] );
			} else {
				/* translators: 1: number, 2: larger number */
				$name = sprintf( __( '%1$d to %2$d BPM', 'earmark-store' ), $params['bpm_min'], $params['bpm_max'] );
			}
			$items[] = array( $name, array( 'bpm_min' => 0, 'bpm_max' => 0 ) + $first ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		}
		if ( $params['key'] ) {
			$items[] = array( Tags::key_label( $params['key'] ), array( 'key' => '' ) + $first );
		}
		if ( '' !== $params['q'] ) {
			$items[] = array( '“' . $params['q'] . '”', array( 'q' => '' ) + $first );
		}
		$html = '<ul class="earmark-chosen" aria-label="' . esc_attr__( 'Chosen filters', 'earmark-store' ) . '">';
		foreach ( $items as list( $name, $without ) ) {
			$html .= '<li><a rel="nofollow" data-earmark-filter href="' . esc_url( self::url( $base, $without ) ) . '">' . esc_html( $name ) . ' <span aria-hidden="true">×</span><span class="screen-reader-text"> ' . esc_html__( 'remove', 'earmark-store' ) . '</span></a></li>';
		}
		return $html . '<li><a class="earmark-clear" rel="nofollow" data-earmark-filter href="' . esc_url( self::url( $base, array( 'sort' => $params['sort'] ) ) ) . '">' . esc_html__( 'Clear all', 'earmark-store' ) . '</a></li></ul>';
	}

	/**
	 * The list of tracks with its head and the pages.
	 *
	 * @param array  $found    Result of search().
	 * @param array  $params   Parameters.
	 * @param int    $per_page Tracks per page.
	 * @param string $title    Heading.
	 * @param array  $args     Arguments for Player::list_html().
	 */
	public static function results_html( array $found, array $params, $per_page, $title, array $args = array() ) {
		$total = count( $found['ids'] );
		$pages = max( 1, (int) ceil( $total / $per_page ) );
		$page  = min( $params['page'], $pages );
		$ids   = array_slice( $found['ids'], ( $page - 1 ) * $per_page, $per_page );
		$html  = '<section class="earmark-results"><div class="earmark-results-head"><h2>' . esc_html( $title ) . ' <span class="earmark-total" data-earmark-total="' . $total . '">' . (int) $total . '</span></h2>';
		if ( count( $ids ) > 1 ) {
			$html .= '<button type="button" class="earmark-button is-quiet earmark-play-all" hidden>' . self::play_all_text() . '</button>';
		}
		if ( Modules::is_on( 'tags' ) && $total > 1 ) {
			$html .= '<ul class="earmark-sort" aria-label="' . esc_attr__( 'Sort by', 'earmark-store' ) . '">';
			$first = isset( $args['numbered'] ) ? __( 'Album order', 'earmark-store' ) : __( 'Newest', 'earmark-store' );
			foreach ( array( '' => $first, 'title' => __( 'Title', 'earmark-store' ), 'bpm' => __( 'BPM', 'earmark-store' ) ) as $sort => $label ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
				$html .= '<li><a rel="nofollow" data-earmark-filter="sort/' . $sort . '" href="' . esc_url( self::url( self::base(), array( 'sort' => $sort, 'page' => 1 ) + $params ) ) . '"' . ( $sort === $params['sort'] ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a></li>'; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			}
			$html .= '</ul>';
		}
		$html .= '</div>' . self::chosen_html( $found, $params );
		$html .= $ids ? Player::list_html( $ids, $args + array( 'label' => $title ) ) : '<p class="earmark-nothing">' . esc_html__( 'No track fits all of this. Remove a filter to see more.', 'earmark-store' ) . '</p>';
		if ( $pages > 1 ) {
			$html .= '<nav class="earmark-pages" aria-label="' . esc_attr__( 'Pages', 'earmark-store' ) . '"><ul>';
			$last  = 0;
			for ( $i = 1; $i <= $pages; $i++ ) {
				if ( 1 !== $i && $i !== $pages && abs( $i - $page ) > 2 ) {
					continue;
				}
				$html .= $i > $last + 1 ? '<li aria-hidden="true">…</li>' : '';
				$last  = $i;
				/* translators: %d: page number */
				$html .= '<li><a rel="nofollow" data-earmark-filter="page/' . $i . '" href="' . esc_url( self::url( self::base(), array( 'page' => $i ) + $params ) ) . '"' . ( $i === $page ? ' aria-current="page"' : '' ) . ' aria-label="' . esc_attr( sprintf( __( 'Page %d', 'earmark-store' ), $i ) ) . '">' . $i . '</a></li>';
			}
			$html .= '</ul></nav>';
		}
		return $html . '</section>';
	}

	/**
	 * Icon and text of "Play all".
	 */
	public static function play_all_text() {
		return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 5v14l11-7z"/></svg>' . esc_html__( 'Play all', 'earmark-store' );
	}

	/**
	 * Tags of an album as a filter over its list.
	 *
	 * @param array $found  Result of search() within the album.
	 * @param array $params Parameters.
	 */
	public static function album_filter_html( array $found, array $params ) {
		$items = '';
		foreach ( $found['facets'] as $category => $facet ) {
			foreach ( $facet as $slug => list( $name, $count ) ) {
				$items .= self::toggle_html( self::base(), $params, $category, (string) $slug, $name, $count );
			}
		}
		return $items ? '<section class="earmark-album-filter"><h2>' . esc_html__( 'Filter by tag', 'earmark-store' ) . '</h2><ul class="earmark-toggles">' . $items . '</ul></section>' : '';
	}

	/* ---- WordPress around it ---- */

	/**
	 * For the script: only the content of the page, without the theme around it (parameter em_part).
	 */
	public static function maybe_partial() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['em_part'] ) || ! is_singular() ) {
			return;
		}
		$album = Modules::is_on( 'albums' ) && is_singular( Albums::TYPE );
		if ( ! $album && ! self::is_in( (string) get_post_field( 'post_content', get_queried_object_id() ) ) ) {
			return;
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		if ( $album ) {
			echo post_password_required( get_queried_object_id() ) ? '' : Albums::page_html( get_queried_object_id() ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped there.
			exit;
		}
		while ( have_posts() ) {
			the_post();
			the_content();
		}
		exit;
	}

	/**
	 * Whether a text contains the music page's block or shortcode.
	 *
	 * @param string $content Content of a post.
	 */
	private static function is_in( $content ) {
		return has_block( 'earmark-store/catalogue', $content ) || has_shortcode( $content, 'earmark_catalogue' );
	}

	/**
	 * Search results are no pages of their own for search engines.
	 *
	 * @param array $robots Directives.
	 */
	public static function robots( $robots ) {
		if ( is_singular() && self::is_filtered( self::params() ) ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}

	/**
	 * Music page and album pages use the whole width below the theme's header. A theme can replace
	 * this with own templates (single-earmark_album, archive-earmark_album); a music page without our
	 * block, or with a page template chosen by hand, stays with the theme.
	 *
	 * @param string $template Template of the theme.
	 */
	public static function template( $template ) {
		$ours = EARMARK_STORE_PATH . 'templates/page.php';
		if ( Modules::is_on( 'albums' ) && ( is_singular( Albums::TYPE ) || is_post_type_archive( Albums::TYPE ) ) ) {
			$name = ( is_singular() ? 'single-' : 'archive-' ) . Albums::TYPE;
			$own  = wp_is_block_theme() ? get_block_template( get_stylesheet() . '//' . $name ) : locate_template( "$name.php" );
			return $own ? $template : $ours;
		}
		$page = (int) Settings::get( 'music_page' );
		if ( $page && is_page( $page ) && ! get_page_template_slug( $page ) ) {
			if ( self::is_in( (string) get_post_field( 'post_content', $page ) ) ) {
				return $ours;
			}
		}
		return $template;
	}
}
