<?php
/**
 * Track box in the product editor, with upload in pieces.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Uploads go to a private temporary file piece by piece, because most hosts limit single uploads to
 * a few megabytes. Saving the product turns the upload into the track's master.
 */
class Track_Editor {
	const MAX_BYTES = 314572800; // 300 MB, limit of the earmark API.

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'add_box' ) );
		add_action( 'edit_form_after_title', array( __CLASS__, 'show_top' ) );
		add_filter( 'postbox_classes_product_woocommerce-product-data', array( __CLASS__, 'fold_product_data' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save' ), 50 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'manage_edit-product_columns', array( __CLASS__, 'column' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
	}

	/**
	 * Whether the editor was opened through "Add track", or shows a track.
	 *
	 * @param int $product_id Product.
	 */
	private static function is_track_screen( $product_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only changes what is shown.
		return isset( $_GET['earmark_track'] ) || Track::get( $product_id );
	}

	/**
	 * Adds the box at the top of the main column.
	 *
	 * @param \WP_Post $post Product.
	 */
	public static function add_box( $post ) {
		// For a track right below the title, for other products between the other boxes.
		$place = self::is_track_screen( $post->ID ) ? 'earmark_top' : 'normal';
		add_meta_box( 'earmark-track', __( 'Track and licences (Earmark)', 'earmark-store' ), array( __CLASS__, 'box' ), 'product', $place, 'high' );
		wp_enqueue_script( 'earmark-store-editor', plugins_url( 'assets/editor.js', EARMARK_STORE_FILE ), array( 'jquery' ), EARMARK_STORE_VERSION, true );
		wp_localize_script(
			'earmark-store-editor',
			'earmarkEditor',
			array(
				'api'       => esc_url_raw( rest_url( 'earmark-store/v1/tracks/' . $post->ID ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'chunk'     => max( 65536, min( 4194304, (int) ( 0.9 * wp_max_upload_size() ) ) ),
				'max'       => self::MAX_BYTES,
				'isTrack'   => (bool) self::is_track_screen( $post->ID ),
				/* translators: %d: percent */
				'uploading' => __( 'Uploading: %d%%', 'earmark-store' ),
				/* translators: %s: file name */
				'uploaded'  => __( '%s is uploaded. Choose licences below, then save the product to start marking.', 'earmark-store' ),
				'failed'    => __( 'The upload failed:', 'earmark-store' ),
				'network'   => __( 'the connection was interrupted. Please choose the file again.', 'earmark-store' ),
				'tooBig'    => __( 'This file is larger than 300 MB, the most earmark accepts.', 'earmark-store' ),
				'leave'     => __( 'The upload is still running.', 'earmark-store' ),
			)
		);
	}

	/**
	 * Prints the box below the title.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function show_top( $post ) {
		if ( 'product' === $post->post_type ) {
			do_meta_boxes( 'product', 'earmark_top', $post );
		}
	}

	/**
	 * WooCommerce's own product box is not needed for a track, so it starts folded.
	 *
	 * @param string[] $classes Classes.
	 */
	public static function fold_product_data( $classes ) {
		if ( self::is_track_screen( get_the_ID() ) ) {
			$classes[] = 'closed';
		}
		return $classes;
	}

	/**
	 * State of a track in words.
	 *
	 * @param array $track Track.
	 */
	public static function state( array $track ) {
		if ( Exclusive::is_sold( $track['product_id'] ) ) {
			return __( 'Sold exclusively. The track has left the store; buyers keep their downloads.', 'earmark-store' );
		}
		switch ( $track['status'] ) {
			case 'ready':
				return __( 'Marked and ready for sale.', 'earmark-store' );
			case 'marking':
				$text = __( 'Your track is being marked. You can close this page; it can be bought as soon as this is done.', 'earmark-store' );
				if ( $track['error'] ) {
					/* translators: %s: error */
					$text .= ' ' . sprintf( __( 'The last attempt failed (%s) and is repeated automatically.', 'earmark-store' ), $track['error'] );
				}
				return $text;
			case 'failed':
				return $track['error'];
			case 'limit':
				/* translators: %s: reason */
				return sprintf( __( '%s This track is saved with its audio, licences and prices, and is marked as soon as there is room. Tracks that are for sale stay for sale.', 'earmark-store' ), $track['error'] );
			default:
				return __( 'Save the product to start marking.', 'earmark-store' );
		}
	}

	/**
	 * The box.
	 *
	 * @param \WP_Post $post Product.
	 */
	public static function box( $post ) {
		$track    = Track::get( $post->ID );
		$is_track = self::is_track_screen( $post->ID );
		$known    = Licences::all();
		$folder   = Storage::check();
		wp_nonce_field( 'earmark_track_' . $post->ID, 'earmark_track_nonce' );

		$prices = array();
		$newer  = array();
		if ( $track ) {
			foreach ( Track::variations( $post->ID ) as $id => $variation ) {
				$prices[ $id ] = $variation->get_regular_price( 'edit' );
				$sold          = Track::licence_of( $variation );
				if ( isset( $known[ $id ] ) && $known[ $id ]['version'] > $sold['version'] ) {
					$newer[ $id ] = $known[ $id ]['version'];
				}
				$known[ $id ] = $sold;
			}
		} else {
			$prices = array_intersect_key( Settings::get( 'licences' ), $known );
		}

		if ( ! Settings::key() ) {
			echo '<p class="earmark-problem">' . esc_html__( 'First connect your shop to earmark.', 'earmark-store' ) . ' <a href="' . esc_url( Admin::url() ) . '">' . esc_html__( 'Go to the setup page', 'earmark-store' ) . '</a></p>';
			return;
		}
		if ( is_wp_error( $folder ) ) {
			echo '<p class="earmark-problem">' . esc_html( $folder->get_error_message() ) . '</p>';
			return;
		}
		?>
		<div class="earmark-box<?php echo $is_track ? '' : ' earmark-folded'; ?>">
			<?php if ( ! $is_track ) : ?>
				<p class="earmark-intro"><?php esc_html_e( 'Is this product a track? Choose its audio file here to sell it with licences.', 'earmark-store' ); ?></p>
			<?php endif; ?>

			<h3><?php esc_html_e( 'Audio file', 'earmark-store' ); ?></h3>
			<?php if ( $track && $track['master'] ) : ?>
				<div class="earmark-track-state" data-earmark-track="<?php echo esc_attr( $track['status'] ); ?>">
					<p><strong><?php echo esc_html( $track['master_name'] ); ?></strong><br><span role="status" class="earmark-status-text earmark-is-<?php echo esc_attr( $track['status'] ); ?>"><?php echo esc_html( self::state( $track ) ); ?></span></p>
					<p><button type="button" class="button earmark-retry" <?php echo in_array( $track['status'], array( 'failed', 'limit' ), true ) ? '' : 'hidden'; ?>><?php esc_html_e( 'Try again', 'earmark-store' ); ?></button></p>
				</div>
			<?php endif; ?>
			<p>
				<label for="earmark-file"><?php echo esc_html( $track && $track['master'] ? __( 'Replace the audio file', 'earmark-store' ) : __( 'Choose the original in full quality', 'earmark-store' ) ); ?></label><br>
				<input type="file" id="earmark-file" accept=".wav,.wave,.flac,.aif,.aiff,.mp3,audio/*">
				<input type="hidden" name="earmark_upload" id="earmark-upload" value="">
				<span class="description"><?php esc_html_e( 'WAV, FLAC or AIFF, up to 300 MB. MP3 works too, with lower quality. The original stays private; visitors only hear a marked preview.', 'earmark-store' ); ?></span>
			</p>
			<div class="earmark-progress" hidden><progress max="100" value="0" aria-labelledby="earmark-upload-text"></progress></div>
			<p id="earmark-upload-text" role="status"></p>

			<div class="earmark-details">
				<h3><?php esc_html_e( 'Licences', 'earmark-store' ); ?></h3>
				<?php Admin::licence_table( $known, $prices, $newer ); ?>

				<h3><?php esc_html_e( 'Details', 'earmark-store' ); ?></h3>
				<p><?php esc_html_e( 'The product name above is the title of the track.', 'earmark-store' ); ?></p>
				<p class="earmark-field">
					<label for="earmark-artist"><?php esc_html_e( 'Artist', 'earmark-store' ); ?></label>
					<input type="text" id="earmark-artist" name="earmark_artist" maxlength="200" value="<?php echo esc_attr( $track ? $track['artist'] : '' ); ?>" placeholder="<?php echo esc_attr( Settings::get( 'artist' ) ? Settings::get( 'artist' ) : get_bloginfo( 'name' ) ); ?>">
				</p>
				<p class="earmark-field">
					<label for="earmark-isrc"><?php esc_html_e( 'ISRC (optional)', 'earmark-store' ); ?></label>
					<input type="text" id="earmark-isrc" name="earmark_isrc" maxlength="15" value="<?php echo esc_attr( $track ? $track['isrc'] : '' ); ?>" placeholder="DEABC2600001">
				</p>
				<?php if ( Modules::is_on( 'purchase_ids' ) ) : ?>
				<p class="earmark-field">
					<label for="earmark-personal"><?php esc_html_e( 'Personal copy for every buyer', 'earmark-store' ); ?></label>
					<select id="earmark-personal" name="earmark_personal">
						<option value=""><?php echo esc_html( Settings::get( 'personal' ) ? __( 'As in the setup (on)', 'earmark-store' ) : __( 'As in the setup (off)', 'earmark-store' ) ); ?></option>
						<option value="yes" <?php selected( $track ? $track['personal'] : '', 'yes' ); ?>><?php esc_html_e( 'On for this track', 'earmark-store' ); ?></option>
						<option value="no" <?php selected( $track ? $track['personal'] : '', 'no' ); ?>><?php esc_html_e( 'Off for this track', 'earmark-store' ); ?></option>
					</select>
				</p>
				<?php endif; ?>
				<?php do_action( 'earmark_store_track_fields', $post->ID ); ?>
				<?php if ( $track && $track['work_id'] ) : ?>
					<p class="description">
						<?php
						/* translators: %s: ID */
						echo esc_html( sprintf( __( 'earmark ID: %s', 'earmark-store' ), $track['work_id'] ) );
						?>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Saves the box. WooCommerce has checked its own nonce and the right to edit before this hook.
	 *
	 * @param int $product_id Product.
	 */
	public static function save( $product_id ) {
		if ( ! isset( $_POST['earmark_track_nonce'] )
			|| ! wp_verify_nonce( sanitize_key( $_POST['earmark_track_nonce'] ), 'earmark_track_' . $product_id )
			|| ! current_user_can( 'edit_post', $product_id ) ) {
			return;
		}
		$upload = isset( $_POST['earmark_upload'] ) ? self::take_upload( sanitize_key( $_POST['earmark_upload'] ), $product_id ) : null;
		if ( ! $upload && ! Track::get( $product_id ) ) {
			return;
		}
		Track::create( $product_id );
		$isrc = isset( $_POST['earmark_isrc'] ) ? strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['earmark_isrc'] ) ) ) ) : '';
		if ( $isrc && ! preg_match( '/^[A-Z]{2}[A-Z0-9]{3}\d{7}$/D', $isrc ) ) {
			Admin::flash( __( 'The ISRC was not saved: it has 12 characters, for example DEABC2600001.', 'earmark-store' ), 'warning' );
			$isrc = '';
		}
		$columns = array(
			'artist' => isset( $_POST['earmark_artist'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['earmark_artist'] ) ), 0, 200 ) : '',
			'isrc'   => $isrc,
		);
		if ( isset( $_POST['earmark_personal'] ) ) { // Only there while the module is on.
			$personal            = sanitize_key( $_POST['earmark_personal'] );
			$columns['personal'] = in_array( $personal, array( 'yes', 'no' ), true ) ? $personal : '';
		}
		DB::update( 'tracks', $columns, array( 'product_id' => $product_id ) );
		if ( $upload ) {
			Track::set_master( $product_id, $upload['master'], $upload['name'] );
		}

		list( $prices, $update, $problems ) = Admin::read_licence_table();
		$problems = array_merge( $problems, Track::sync_variations( $product_id, $prices, $update ) );
		if ( ! $prices ) {
			$problems[] = __( 'Choose at least one licence with a price, otherwise the track cannot be bought.', 'earmark-store' );
		}
		foreach ( $problems as $problem ) {
			Admin::flash( $problem, 'warning' );
		}
		do_action( 'earmark_store_save_track', $product_id );

		$track = Track::get( $product_id );
		if ( 'new' === $track['status'] && $track['master'] ) {
			Track_Marking::start( $product_id );
		} elseif ( 'ready' === $track['status'] ) {
			Marking::schedule_hook( 'earmark_store_record', $product_id );
		}
	}

	/**
	 * Turns a finished upload of this user and product into a master file.
	 *
	 * @param string $id         Upload.
	 * @param int    $product_id Product.
	 */
	private static function take_upload( $id, $product_id ) {
		$upload = self::upload( $id, $product_id );
		if ( ! $upload || empty( $upload['type'] ) ) {
			return null;
		}
		delete_transient( 'earmark_upload_' . $id );
		$master = Storage::move( $upload['file'], 'masters' );
		return $master ? array(
			'master' => $master,
			'name'   => $upload['name'],
		) : null;
	}

	/**
	 * A running upload, if it belongs to this user and product.
	 *
	 * @param string $id         Upload.
	 * @param int    $product_id Product.
	 */
	private static function upload( $id, $product_id ) {
		$upload = preg_match( '/^[0-9a-f]{32}$/D', $id ) ? get_transient( 'earmark_upload_' . $id ) : null;
		return is_array( $upload ) && get_current_user_id() === $upload['user'] && (int) $product_id === $upload['product'] ? $upload : null;
	}

	/**
	 * REST routes of the editor.
	 */
	public static function routes() {
		$base       = '/tracks/(?P<product>\d+)';
		$permission = static function ( $request ) {
			$id = (int) $request['product'];
			return 'product' === get_post_type( $id ) && current_user_can( 'edit_post', $id ) && current_user_can( 'upload_files' );
		};
		$routes     = array(
			"$base/upload"                      => array( 'POST', 'start_upload' ),
			"$base/upload/(?P<id>[0-9a-f]{32})" => array( 'POST', 'receive_piece' ),
			"$base/status"                      => array( 'GET', 'get_status' ),
			"$base/retry"                       => array( 'POST', 'retry' ),
		);
		foreach ( $routes as $route => list( $method, $callback ) ) {
			register_rest_route(
				'earmark-store/v1',
				$route,
				array(
					'methods'             => $method,
					'permission_callback' => $permission,
					'callback'            => array( __CLASS__, $callback ),
				)
			);
		}
	}

	/**
	 * Starts an upload: { name, size } → { id }.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function start_upload( $request ) {
		$name = mb_substr( sanitize_file_name( (string) $request['name'] ), -150 );
		$size = (int) $request['size'];
		if ( ! preg_match( '/\.(wave?|flac|aiff?|mp3)$/iD', $name ) ) {
			return new \WP_Error( 'earmark_type', __( 'Please choose a WAV, FLAC, AIFF or MP3 file.', 'earmark-store' ), array( 'status' => 400 ) );
		}
		if ( $size < 16 || $size > self::MAX_BYTES ) {
			return new \WP_Error( 'earmark_size', __( 'The file is empty or larger than 300 MB.', 'earmark-store' ), array( 'status' => 400 ) );
		}
		$safe = Storage::check();
		if ( is_wp_error( $safe ) ) {
			return new \WP_Error( 'earmark_folder', $safe->get_error_message(), array( 'status' => 500 ) );
		}
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( Storage::folder() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- disabled on some hosts.
		if ( false !== $free && $free < 2 * $size + 50 * MB_IN_BYTES ) {
			return new \WP_Error( 'earmark_space', __( 'There is not enough free space on your web server.', 'earmark-store' ), array( 'status' => 507 ) );
		}
		$file   = Storage::new_name( 'tmp' );
		$handle = Storage::create( $file );
		if ( ! $handle ) {
			return new \WP_Error( 'earmark_folder', __( 'The private folder cannot be written to.', 'earmark-store' ), array( 'status' => 500 ) );
		}
		fclose( $handle );
		$id = bin2hex( random_bytes( 16 ) );
		set_transient(
			'earmark_upload_' . $id,
			array(
				'user'    => get_current_user_id(),
				'product' => (int) $request['product'],
				'file'    => $file,
				'name'    => $name,
				'size'    => $size,
				'type'    => '',
			),
			DAY_IN_SECONDS
		);
		return array( 'id' => $id );
	}

	/**
	 * Appends one piece (raw body, ?offset=) and answers with the number of bytes received so far.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function receive_piece( $request ) {
		$upload = self::upload( $request['id'], (int) $request['product'] );
		if ( ! $upload || $upload['type'] ) {
			return new \WP_Error( 'earmark_upload', __( 'This upload has expired. Please choose the file again.', 'earmark-store' ), array( 'status' => 404 ) );
		}
		$have  = Storage::size( $upload['file'] );
		$piece = $request->get_body();
		if ( (int) $request->get_param( 'offset' ) !== $have ) {
			return array( 'received' => $have ); // A repeated piece; the browser continues from here.
		}
		if ( '' === $piece || $have + strlen( $piece ) > $upload['size'] ) {
			return new \WP_Error( 'earmark_upload', __( 'The upload does not match the file.', 'earmark-store' ), array( 'status' => 400 ) );
		}
		if ( 0 === $have && '' === Storage::audio_type( substr( $piece, 0, 16 ) ) ) {
			Storage::delete( $upload['file'] );
			delete_transient( 'earmark_upload_' . $request['id'] );
			return new \WP_Error( 'earmark_type', __( 'This is not a WAV, FLAC, AIFF or MP3 file, whatever its name says.', 'earmark-store' ), array( 'status' => 415 ) );
		}
		$handle  = Storage::open( $upload['file'], 'ab' );
		$written = $handle ? fwrite( $handle, $piece ) : 0;
		if ( $handle ) {
			fclose( $handle );
		}
		if ( strlen( $piece ) !== $written ) {
			return new \WP_Error( 'earmark_space', __( 'The file could not be saved. Is the disk of your web server full?', 'earmark-store' ), array( 'status' => 507 ) );
		}
		$have += $written;
		if ( $have === $upload['size'] ) {
			$upload['type'] = Storage::type_of( $upload['file'] );
			set_transient( 'earmark_upload_' . $request['id'], $upload, DAY_IN_SECONDS );
		}
		return array( 'received' => $have );
	}

	/**
	 * State of the track for the open editor page.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function get_status( $request ) {
		$track = Track::get( (int) $request['product'] );
		return array(
			'status' => $track ? $track['status'] : '',
			'text'   => $track ? self::state( $track ) : '',
		);
	}

	/**
	 * Starts marking again after a failure.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function retry( $request ) {
		$track = Track::get( (int) $request['product'] );
		if ( $track && $track['master'] && 'ready' !== $track['status'] ) {
			Track_Marking::start( $track['product_id'] );
		}
		return self::get_status( $request );
	}

	/**
	 * Column in the product list.
	 *
	 * @param string[] $columns Columns.
	 */
	public static function column( $columns ) {
		$columns['earmark'] = __( 'Earmark', 'earmark-store' );
		return $columns;
	}

	/**
	 * Its content.
	 *
	 * @param string $column     Column.
	 * @param int    $product_id Product.
	 */
	public static function column_content( $column, $product_id ) {
		$track = 'earmark' === $column ? Track::get( $product_id ) : null;
		if ( ! $track ) {
			return;
		}
		$labels = array(
			'new'     => __( 'Not saved yet', 'earmark-store' ),
			'marking' => __( 'Being marked', 'earmark-store' ),
			'ready'   => __( 'Ready', 'earmark-store' ),
			'failed'  => __( 'Problem', 'earmark-store' ),
			'limit'   => __( 'Waiting for your plan', 'earmark-store' ),
		);
		$sold   = Exclusive::is_sold( $product_id );
		$class  = $sold || 'ready' === $track['status'] ? 'earmark-good' : ( in_array( $track['status'], array( 'failed', 'limit' ), true ) ? 'earmark-bad' : '' );
		echo '<span class="earmark-badge ' . esc_attr( $class ) . '">' . esc_html( $sold ? __( 'Sold exclusively', 'earmark-store' ) : $labels[ $track['status'] ] ) . '</span>';
	}
}
