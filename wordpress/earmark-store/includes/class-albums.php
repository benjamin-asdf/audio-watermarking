<?php
/**
 * Module "Albums and playlists": pages with a cover, a description and tracks in a chosen order.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * A post type whose posts hold a list of product ids. Nothing here can be bought; tracks are.
 */
class Albums {
	const TYPE     = 'earmark_album';
	const META     = '_earmark_tracks';
	const KIND     = '_earmark_kind'; // album or playlist.
	const PER_PAGE = 24;

	/**
	 * Track lists of all published albums, newest first; loaded once per request.
	 *
	 * @var array|null
	 */
	private static $all = null;

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register' ), 9 );
		add_action( 'add_meta_boxes_' . self::TYPE, array( __CLASS__, 'add_box' ) );
		add_action( 'save_post_' . self::TYPE, array( __CLASS__, 'save' ) );
		add_filter( 'enter_title_here', array( __CLASS__, 'title_hint' ), 10, 2 );
		add_filter( 'manage_' . self::TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::TYPE . '_posts_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
		add_action( 'pre_get_posts', array( __CLASS__, 'archive_query' ) );
		add_action( 'admin_notices', array( __CLASS__, 'edit_hint' ) );
		add_filter( 'parent_file', array( __CLASS__, 'menu_parent' ) );
	}

	/**
	 * Registers the post type. The classic edit screen is enough: title, text, cover, tracks.
	 */
	public static function register() {
		register_post_type(
			self::TYPE,
			array(
				'labels'          => array(
					'name'                  => __( 'Albums and playlists', 'earmark-store' ),
					'singular_name'         => __( 'Album or playlist', 'earmark-store' ),
					'menu_name'             => __( 'Albums', 'earmark-store' ),
					'all_items'             => __( 'Albums', 'earmark-store' ),
					'add_new'               => __( 'Add album or playlist', 'earmark-store' ),
					'add_new_item'          => __( 'Add album or playlist', 'earmark-store' ),
					'edit_item'             => __( 'Edit album or playlist', 'earmark-store' ),
					'view_item'             => __( 'View page', 'earmark-store' ),
					'search_items'          => __( 'Search albums', 'earmark-store' ),
					'not_found'             => __( 'No albums yet.', 'earmark-store' ),
					'not_found_in_trash'    => __( 'No albums in the trash.', 'earmark-store' ),
					'featured_image'        => __( 'Cover', 'earmark-store' ),
					'set_featured_image'    => __( 'Choose a cover', 'earmark-store' ),
					'remove_featured_image' => __( 'Remove the cover', 'earmark-store' ),
					'use_featured_image'    => __( 'Use as cover', 'earmark-store' ),
					'item_published'        => __( 'The page is online.', 'earmark-store' ),
					'item_updated'          => __( 'Saved.', 'earmark-store' ),
				),
				'public'          => true,
				'show_in_menu'    => false, // Admin::menu() puts it behind the setup page.
				'show_in_rest'    => false,
				'has_archive'     => true,
				'rewrite'         => array(
					'slug'       => 'albums',
					'with_front' => false,
				),
				'supports'        => array( 'title', 'editor', 'thumbnail' ),
				'capability_type' => 'product',
				'map_meta_cap'    => true,
			)
		);
		if ( ! current_theme_supports( 'post-thumbnails' ) ) {
			add_theme_support( 'post-thumbnails', array( self::TYPE ) );
		}
	}

	/* ---- Data ---- */

	/**
	 * Product ids as saved, including tracks that are not for sale (any more).
	 *
	 * @param int $album_id Album.
	 * @return int[]
	 */
	private static function saved( $album_id ) {
		return wp_parse_id_list( get_post_meta( $album_id, self::META, true ) );
	}

	/**
	 * Tracks of a published album that are for sale, in its order.
	 *
	 * @param int $album_id Album.
	 */
	public static function tracks( $album_id ) {
		if ( self::TYPE !== get_post_type( $album_id ) || 'publish' !== get_post_status( $album_id ) || post_password_required( $album_id ) ) {
			return array();
		}
		return Player::tracks( array( 'ids' => self::saved( $album_id ) ? self::saved( $album_id ) : array( 0 ) ) );
	}

	/**
	 * All published albums and playlists, newest first: id => title, kind, tracks, cover.
	 */
	private static function all() {
		global $wpdb;
		if ( null === self::$all ) {
			self::$all = array();
			$rows      = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_title, MAX(CASE WHEN m.meta_key = %s THEN m.meta_value END), MAX(CASE WHEN m.meta_key = %s THEN m.meta_value END), MAX(CASE WHEN m.meta_key = '_thumbnail_id' THEN m.meta_value END)
					FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key IN (%s, %s, '_thumbnail_id')
					WHERE p.post_type = %s AND p.post_status = 'publish' AND p.post_password = ''
					GROUP BY p.ID ORDER BY p.post_date DESC, p.ID DESC",
					self::KIND,
					self::META,
					self::KIND,
					self::META,
					self::TYPE
				),
				ARRAY_N
			);
			foreach ( $rows as $row ) {
				self::$all[ (int) $row[0] ] = array(
					'title'  => html_entity_decode( wp_strip_all_tags( $row[1] ), ENT_QUOTES, 'UTF-8' ),
					'kind'   => 'playlist' === $row[2] ? 'playlist' : 'album',
					'tracks' => wp_parse_id_list( (string) maybe_unserialize( $row[3] ) ),
					'cover'  => (int) $row[4],
				);
			}
		}
		return self::$all;
	}

	/**
	 * Newest album that has a track for sale, 0 if there is none.
	 */
	public static function newest() {
		foreach ( self::all() as $id => $album ) {
			if ( 'album' === $album['kind'] && self::tracks( $id ) ) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Cover of the album a track is on; albums go before playlists.
	 *
	 * @param int $product_id Product.
	 */
	public static function cover_of_track( $product_id ) {
		static $covers = null;
		if ( null === $covers ) {
			$covers = array();
			foreach ( array( 'album', 'playlist' ) as $kind ) {
				foreach ( wp_list_filter( self::all(), array( 'kind' => $kind ) ) as $album ) {
					$covers += $album['cover'] ? array_fill_keys( $album['tracks'], $album['cover'] ) : array();
				}
			}
		}
		return isset( $covers[ $product_id ] ) ? $covers[ $product_id ] : 0;
	}

	/**
	 * Titles of the albums a track is on, for the text search: product id => text.
	 */
	public static function titles_by_track() {
		$titles = array();
		foreach ( self::all() as $album ) {
			foreach ( $album['tracks'] as $id ) {
				$titles[ $id ] = ( isset( $titles[ $id ] ) ? $titles[ $id ] . ' ' : '' ) . $album['title'];
			}
		}
		return $titles;
	}

	/**
	 * Albums for the choice in the block editor.
	 */
	public static function choices() {
		$choices = array();
		foreach ( self::all() as $id => $album ) {
			$choices[] = array(
				'value' => $id,
				'label' => $album['title'],
			);
		}
		return $choices;
	}

	/**
	 * Address of the list of albums or playlists, '' if there are none.
	 *
	 * @param string $kind album or playlist.
	 */
	public static function archive_url( $kind ) {
		if ( ! wp_list_filter( self::all(), array( 'kind' => $kind ) ) ) {
			return '';
		}
		$url = (string) get_post_type_archive_link( self::TYPE );
		return 'playlist' === $kind ? add_query_arg( 'em_kind', 'playlist', $url ) : $url;
	}

	/* ---- Pages ---- */

	/**
	 * Which kind the list shows.
	 */
	private static function archive_kind() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET['em_kind'] ) && 'playlist' === $_GET['em_kind'] ? 'playlist' : 'album';
	}

	/**
	 * The list shows one kind, 24 per page.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function archive_query( $query ) {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_post_type_archive( self::TYPE ) ) {
			return;
		}
		$query->set( 'posts_per_page', self::PER_PAGE );
		$query->set( 'post__in', array_merge( array( 0 ), array_keys( wp_list_filter( self::all(), array( 'kind' => self::archive_kind() ) ) ) ) );
	}

	/**
	 * Covers as a grid or row of links.
	 *
	 * @param int[]  $ids  Albums.
	 * @param string $size Image size attribute.
	 */
	private static function cards_html( array $ids, $size ) {
		$all  = self::all();
		$html = '';
		_prime_post_caches( $ids, false );
		_prime_post_caches( array_filter( array_map( 'get_post_thumbnail_id', $ids ) ), false );
		$sellable = array_flip( Player::tracks_for_sale() );
		foreach ( $ids as $id ) {
			$count = count( array_intersect_key( array_flip( $all[ $id ]['tracks'] ), $sellable ) );
			$html .= '<li class="earmark-album-card"><a href="' . esc_url( get_permalink( $id ) ) . '">' . Player::cover_html( $all[ $id ]['cover'], 'medium_large', $size )
				/* translators: %d: number of tracks */
				. '<span class="earmark-album-title">' . esc_html( $all[ $id ]['title'] ) . '</span> <span class="earmark-album-count">' . esc_html( sprintf( _n( '%d track', '%d tracks', $count, 'earmark-store' ), $count ) ) . '</span></a></li>';
		}
		return $html;
	}

	/**
	 * A row of covers on the music page.
	 *
	 * @param string $kind   album or playlist.
	 * @param string $title  Heading.
	 * @param int    $except Album to leave out.
	 */
	public static function row_html( $kind, $title, $except = 0 ) {
		$ids = array_keys( wp_list_filter( self::all(), array( 'kind' => $kind ) ) );
		$ids = array_values( array_diff( $ids, array( $except ) ) );
		if ( ! $ids ) {
			return '';
		}
		$more = count( $ids ) > 5 ? '<a class="earmark-all" href="' . esc_url( self::archive_url( $kind ) ) . '">' . esc_html__( 'Show all', 'earmark-store' ) . '<span class="screen-reader-text"> ' . esc_html( $title ) . '</span></a>' : '';
		return '<section class="earmark-row"><div class="earmark-row-head"><h2>' . esc_html( $title ) . '</h2>' . $more . '</div><ul class="earmark-covers">' . self::cards_html( array_slice( $ids, 0, 12 ), '(max-width: 640px) 45vw, 220px' ) . '</ul></section>';
	}

	/**
	 * Albums whose title fits the search text.
	 *
	 * @param string $text Search text.
	 */
	public static function matches_html( $text ) {
		$ids = array();
		foreach ( self::all() as $id => $album ) {
			if ( false !== mb_stripos( remove_accents( $album['title'] ), remove_accents( $text ) ) ) {
				$ids[] = $id;
			}
		}
		return $ids ? '<section class="earmark-row"><div class="earmark-row-head"><h2>' . esc_html__( 'Albums and playlists', 'earmark-store' ) . '</h2></div><ul class="earmark-covers">' . self::cards_html( array_slice( $ids, 0, 12 ), '(max-width: 640px) 45vw, 220px' ) . '</ul></section>' : '';
	}

	/**
	 * Cover, title, text and "Play all".
	 *
	 * @param int $album_id Album.
	 * @param int $level    Heading level: 1 on its own page, 2 on the music page.
	 */
	public static function hero_html( $album_id, $level ) {
		$album   = get_post( $album_id );
		$ids     = self::tracks( $album_id );
		$seconds = array_sum( array_column( Track::many( $ids ), 'duration' ) );
		$kind    = isset( self::all()[ $album_id ] ) ? self::all()[ $album_id ]['kind'] : 'album';
		$title   = esc_html( Track::title( $album_id ) );
		$minutes = max( 1, (int) round( $seconds / 60 ) );
		/* translators: 1: "3 tracks", 2: "12 minutes" */
		$facts = $ids ? sprintf( __( '%1$s, %2$s', 'earmark-store' ), sprintf( _n( '%d track', '%d tracks', count( $ids ), 'earmark-store' ), count( $ids ) ), sprintf( _n( '%d minute', '%d minutes', $minutes, 'earmark-store' ), $minutes ) ) : __( 'No tracks for sale at the moment.', 'earmark-store' ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment
		$html  = '<header class="earmark-hero">' . Player::cover_html( (int) get_post_thumbnail_id( $album_id ), 'large', '(max-width: 640px) 92vw, 480px' ) . '<div class="earmark-hero-text">'
			. '<p class="earmark-kind">' . esc_html( 'playlist' === $kind ? __( 'Playlist', 'earmark-store' ) : __( 'Album', 'earmark-store' ) ) . '</p>'
			. ( 1 === $level ? "<h1>$title</h1>" : '<h2><a href="' . esc_url( get_permalink( $album_id ) ) . '">' . $title . '</a></h2>' )
			. '<p class="earmark-facts">' . esc_html( $facts ) . '</p>'
			. '<div class="earmark-text">' . wp_kses_post( wpautop( wptexturize( $album->post_content ) ) ) . '</div>';
		if ( $ids ) {
			$html .= '<p class="earmark-hero-actions"><button type="button" class="earmark-button earmark-play-all" hidden>' . Catalogue::play_all_text() . '</button></p>'
				. '<p class="earmark-promise">' . esc_html__( 'Every track is licensed on its own: choose a licence next to it.', 'earmark-store' ) . '</p>';
		}
		return $html . '</div></header>';
	}

	/**
	 * Page of one album.
	 *
	 * @param int $album_id Album.
	 */
	public static function page_html( $album_id ) {
		Player::enqueue();
		wp_enqueue_script( 'earmark-store-catalogue' );
		$kind   = isset( self::all()[ $album_id ] ) ? self::all()[ $album_id ]['kind'] : 'album';
		$params = Catalogue::params();
		$found  = Catalogue::search( $params, self::tracks( $album_id ) );
		$tags   = Modules::is_on( 'tags' ) && 'artist' !== Looks::pick();
		return '<div ' . Looks::attributes( '', 'earmark-catalogue earmark-album-page' ) . '>'
			. ( 'artist' === Looks::pick() ? '' : Catalogue::top_html( Catalogue::params(), $kind ) )
			. self::hero_html( $album_id, 1 )
			. ( $tags ? '<div data-earmark-part="filters">' . Catalogue::album_filter_html( $found, $params ) . '</div>' : '' )
			. '<div class="earmark-main" data-earmark-part="results">'
			. Catalogue::results_html( $found, $params, 100, __( 'Tracks', 'earmark-store' ), array( 'numbered' => true ) )
			. '</div>' . self::row_html( $kind, 'playlist' === $kind ? __( 'More playlists', 'earmark-store' ) : __( 'More albums', 'earmark-store' ), $album_id ) . '</div>';
	}

	/**
	 * Page with all albums or all playlists.
	 */
	public static function archive_html() {
		global $wp_query;
		Player::enqueue();
		$kind  = self::archive_kind();
		$title = 'playlist' === $kind ? __( 'Playlists', 'earmark-store' ) : __( 'Albums', 'earmark-store' );
		$ids   = array_values( array_intersect( wp_list_pluck( $wp_query->posts, 'ID' ), array_keys( self::all() ) ) );
		$links = paginate_links( array( 'type' => 'array' ) );
		return '<div ' . Looks::attributes( '', 'earmark-catalogue earmark-archive' ) . '>' . Catalogue::top_html( array_merge( Catalogue::params(), array( 'q' => '' ) ), $kind )
			. '<div class="earmark-main"><h1 class="earmark-heading">' . esc_html( $title ) . ' <span class="earmark-total">' . (int) $wp_query->found_posts . '</span></h1>'
			. ( $ids ? '<ul class="earmark-covers is-grid">' . self::cards_html( $ids, '(max-width: 640px) 45vw, 320px' ) . '</ul>' : '<p>' . esc_html__( 'Nothing here yet.', 'earmark-store' ) . '</p>' )
			. ( $links ? '<nav class="earmark-pages" aria-label="' . esc_attr__( 'Pages', 'earmark-store' ) . '"><ul><li>' . implode( '</li><li>', $links ) . '</li></ul></nav>' : '' )
			. '</div></div>';
	}

	/* ---- Editing ---- */

	/**
	 * Hint in the empty title field.
	 *
	 * @param string   $text Text.
	 * @param \WP_Post $post Post.
	 */
	public static function title_hint( $text, $post ) {
		return self::TYPE === $post->post_type ? __( 'Title of the album or playlist', 'earmark-store' ) : $text;
	}

	/**
	 * Keeps our menu open on the screens of albums.
	 *
	 * @param string $file Menu.
	 */
	public static function menu_parent( $file ) {
		global $submenu_file;
		$screen = get_current_screen();
		if ( ! $screen || self::TYPE !== $screen->post_type ) {
			return $file;
		}
		$submenu_file = 'edit.php?post_type=' . self::TYPE; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- the only way to mark the entry.
		return Admin::PAGE;
	}

	/**
	 * One sentence on top of the edit screen.
	 */
	public static function edit_hint() {
		$screen = get_current_screen();
		if ( $screen && 'post' === $screen->base && self::TYPE === $screen->post_type ) {
			echo '<p class="earmark-hint">' . esc_html__( 'Give it a title, write a few words about it, choose a cover on the right and add tracks below. Then publish.', 'earmark-store' ) . '</p>';
		}
	}

	/**
	 * The box with the tracks.
	 */
	public static function add_box() {
		add_meta_box( 'earmark-album', __( 'Tracks', 'earmark-store' ), array( __CLASS__, 'box' ), self::TYPE, 'normal', 'high' );
	}

	/**
	 * Its content: chosen tracks in order, and a search over all others.
	 *
	 * @param \WP_Post $post Album.
	 */
	public static function box( $post ) {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT t.product_id, p.post_title, t.artist, t.status, p.post_status FROM %i t JOIN {$wpdb->posts} p ON p.ID = t.product_id WHERE p.post_status IN ('publish', 'draft', 'pending', 'future') ORDER BY p.post_date DESC", DB::table( 'tracks' ) ), ARRAY_A );
		$known = array();
		foreach ( $rows as $row ) {
			$known[ (int) $row['product_id'] ] = array(
				'id'    => (int) $row['product_id'],
				'title' => html_entity_decode( wp_strip_all_tags( $row['post_title'] ), ENT_QUOTES, 'UTF-8' ),
				'note'  => 'ready' === $row['status'] && 'publish' === $row['post_status'] ? '' : __( 'not for sale yet', 'earmark-store' ),
			);
		}
		$chosen = array_values( array_intersect( self::saved( $post->ID ), array_keys( $known ) ) );
		wp_enqueue_script( 'earmark-store-album', plugins_url( 'assets/album.js', EARMARK_STORE_FILE ), array( 'jquery', 'jquery-ui-sortable' ), EARMARK_STORE_VERSION, true );
		wp_localize_script(
			'earmark-store-album',
			'earmarkAlbum',
			array(
				'tracks' => array_values( $known ),
				'chosen' => $chosen,
				/* translators: %s: track */
				'up'     => __( 'Move %s up', 'earmark-store' ),
				/* translators: %s: track */
				'down'   => __( 'Move %s down', 'earmark-store' ),
				/* translators: %s: track */
				'remove' => __( 'Remove %s', 'earmark-store' ),
				/* translators: %s: track */
				'add'    => __( 'Add %s', 'earmark-store' ),
				/* translators: 1: track, 2: position, 3: number of tracks */
				'moved'  => __( '%1$s is now track %2$d of %3$d.', 'earmark-store' ),
				/* translators: %s: track */
				'gone'   => __( '%s was removed.', 'earmark-store' ),
				'empty'  => __( 'No tracks yet. Add some from the list below.', 'earmark-store' ),
				'none'   => __( 'No other track fits.', 'earmark-store' ),
			)
		);
		wp_nonce_field( 'earmark_album_' . $post->ID, 'earmark_album_nonce' );
		$kind = get_post_meta( $post->ID, self::KIND, true );
		?>
		<div class="earmark-box">
			<fieldset class="earmark-kind-choice"><legend class="screen-reader-text"><?php esc_html_e( 'Kind', 'earmark-store' ); ?></legend>
				<label><input type="radio" name="earmark_kind" value="album" <?php checked( 'playlist' !== $kind ); ?>> <?php esc_html_e( 'Album: a release of yours', 'earmark-store' ); ?></label>
				<label><input type="radio" name="earmark_kind" value="playlist" <?php checked( $kind, 'playlist' ); ?>> <?php esc_html_e( 'Playlist: a selection, for example for a mood', 'earmark-store' ); ?></label>
			</fieldset>
			<input type="hidden" name="earmark_tracks" id="earmark-tracks" value="<?php echo esc_attr( implode( ',', $chosen ) ); ?>">
			<h3><?php esc_html_e( 'On it, in this order', 'earmark-store' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Drag a track to its place, or use the arrows.', 'earmark-store' ); ?></p>
			<ol id="earmark-chosen"></ol>
			<p id="earmark-album-say" class="screen-reader-text" role="status"></p>
			<h3><label for="earmark-find"><?php esc_html_e( 'Add tracks', 'earmark-store' ); ?></label></h3>
			<p><input type="search" id="earmark-find" class="regular-text" placeholder="<?php esc_attr_e( 'Search your tracks', 'earmark-store' ); ?>"></p>
			<ul id="earmark-others"></ul>
		</div>
		<?php
	}

	/**
	 * Saves kind and tracks. WordPress has checked the right to edit; the nonce shows that our box was there.
	 *
	 * @param int $post_id Album.
	 */
	public static function save( $post_id ) {
		if ( ! isset( $_POST['earmark_album_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['earmark_album_nonce'] ), 'earmark_album_' . $post_id )
			|| ! current_user_can( 'edit_post', $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$ids = isset( $_POST['earmark_tracks'] ) ? wp_parse_id_list( sanitize_text_field( wp_unslash( $_POST['earmark_tracks'] ) ) ) : array();
		update_post_meta( $post_id, self::META, implode( ',', array_slice( array_filter( $ids ), 0, 500 ) ) );
		update_post_meta( $post_id, self::KIND, isset( $_POST['earmark_kind'] ) && 'playlist' === $_POST['earmark_kind'] ? 'playlist' : 'album' );
		self::$all = null;
	}

	/**
	 * Columns of the list in the admin area.
	 *
	 * @param array $columns Columns.
	 */
	public static function columns( $columns ) {
		return array_merge( array_slice( $columns, 0, 2 ), array( 'earmark_kind' => __( 'Kind', 'earmark-store' ), 'earmark_tracks' => __( 'Tracks', 'earmark-store' ) ), array_slice( $columns, 2 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}

	/**
	 * Their content.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Album.
	 */
	public static function column_content( $column, $post_id ) {
		if ( 'earmark_kind' === $column ) {
			echo esc_html( 'playlist' === get_post_meta( $post_id, self::KIND, true ) ? __( 'Playlist', 'earmark-store' ) : __( 'Album', 'earmark-store' ) );
		} elseif ( 'earmark_tracks' === $column ) {
			echo (int) count( self::saved( $post_id ) );
		}
	}
}
