<?php
/**
 * Setup page and notices.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * The "Earmark" menu.
 */
class Admin {
	const PAGE       = 'earmark-store';
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_earmark_save_setup', array( __CLASS__, 'save' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( EARMARK_STORE_FILE ), array( __CLASS__, 'plugin_link' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
	}

	/**
	 * Menu entries.
	 */
	public static function menu() {
		add_menu_page( __( 'Earmark', 'earmark-store' ), __( 'Earmark', 'earmark-store' ), self::CAPABILITY, self::PAGE, array( __CLASS__, 'page' ), 'dashicons-format-audio', 56 );
		add_submenu_page( self::PAGE, __( 'Setup', 'earmark-store' ), __( 'Setup', 'earmark-store' ), self::CAPABILITY, self::PAGE, array( __CLASS__, 'page' ) );
		add_submenu_page( self::PAGE, __( 'Add track', 'earmark-store' ), __( 'Add track', 'earmark-store' ), 'edit_products', 'post-new.php?post_type=product&earmark_track=1' );
		if ( Modules::is_on( 'albums' ) ) {
			add_submenu_page( self::PAGE, __( 'Albums', 'earmark-store' ), __( 'Albums', 'earmark-store' ), 'edit_products', 'edit.php?post_type=' . Albums::TYPE );
		}
		if ( Modules::is_on( 'ai' ) ) {
			$waiting = Analysis::count( 'ready' );
			$title   = __( 'Tag suggestions', 'earmark-store' );
			add_submenu_page( self::PAGE, $title, esc_html( $title ) . ( $waiting ? ' <span class="awaiting-mod">' . $waiting . '</span>' : '' ), 'edit_others_products', Analysis::PAGE, array( Analysis::class, 'page' ) );
		}
		add_submenu_page( self::PAGE, __( 'Look', 'earmark-store' ), __( 'Look', 'earmark-store' ), self::CAPABILITY, Looks::PAGE, array( Looks::class, 'page' ) );
		add_submenu_page( self::PAGE, __( 'Modules', 'earmark-store' ), __( 'Modules', 'earmark-store' ), self::CAPABILITY, Modules::PAGE, array( Modules::class, 'page' ) );
	}

	/**
	 * Link in the plugin list.
	 *
	 * @param string[] $links Links.
	 */
	public static function plugin_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Setup', 'earmark-store' ) . '</a>' );
		return $links;
	}

	/**
	 * URL of the setup page.
	 */
	public static function url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * Styles and scripts on our screens.
	 */
	public static function assets() {
		$screen = get_current_screen();
		$ours   = $screen && ( 'toplevel_page_' . self::PAGE === $screen->id || preg_match( '/_page_earmark-(modules|look|suggestions)$/D', $screen->id ) || in_array( $screen->id, array( 'product', 'edit-product', Albums::TYPE, 'shop_order', 'woocommerce_page_wc-orders' ), true ) );
		if ( $ours ) {
			wp_enqueue_style( 'earmark-store-admin', plugins_url( 'assets/admin.css', EARMARK_STORE_FILE ), array(), EARMARK_STORE_VERSION );
		}
	}

	/**
	 * Shows a message on the next admin page.
	 *
	 * @param string $message Message.
	 * @param string $type    success, warning or error.
	 */
	public static function flash( $message, $type = 'success' ) {
		$key     = 'earmark_flash_' . get_current_user_id();
		$waiting = get_transient( $key );
		$waiting = is_array( $waiting ) ? $waiting : array();
		set_transient( $key, array_merge( $waiting, array( array( $type, $message ) ) ), 300 );
	}

	/**
	 * Messages, and a reminder while something needs the producer.
	 */
	public static function notices() {
		if ( ! current_user_can( 'edit_products' ) ) {
			return;
		}
		$key     = 'earmark_flash_' . get_current_user_id();
		$waiting = get_transient( $key );
		if ( is_array( $waiting ) ) {
			delete_transient( $key );
			foreach ( $waiting as list( $type, $message ) ) {
				echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
			}
		}
		$screen = get_current_screen();
		if ( ! current_user_can( self::CAPABILITY ) || ! $screen || 'toplevel_page_' . self::PAGE === $screen->id ) {
			return;
		}
		$count = count( Sales::problems() );
		if ( $count ) {
			/* translators: %d: number of sales */
			$text = sprintf( _n( '%d sale needs your attention.', '%d sales need your attention.', $count, 'earmark-store' ), $count );
			echo '<div class="notice notice-error"><p><strong>Earmark:</strong> ' . esc_html( $text ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Show', 'earmark-store' ) . '</a></p></div>';
		}
	}

	/**
	 * Suggested text for the privacy policy.
	 */
	public static function privacy_text() {
		wp_add_privacy_policy_content(
			'Earmark Store',
			wp_kses_post( '<p>' . __( 'Music files sold here carry an inaudible ID. If personal copies are switched on, each purchase gets its own ID, created with the service earmark. earmark receives a random buyer number, the track and the licence, but no name, email address or other data about you. Only this shop can connect the number with your order.', 'earmark-store' ) . '</p>' )
		);
	}

	/**
	 * The setup page.
	 */
	public static function page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$settings = Settings::all();
		$key      = Settings::key();
		$tested   = get_option( 'earmark_store_tested' );
		$ok       = $key && is_array( $tested ) && hash_equals( $tested['key'], wp_hash( $key ) );
		$licences = Licences::all();
		$folder   = Storage::check();
		?>
		<div class="wrap earmark-setup">
			<h1><?php esc_html_e( 'Earmark: sell your music', 'earmark-store' ); ?></h1>
			<?php self::problems(); ?>
			<?php
			$waiting = (bool) Plan::waiting();
			if ( $waiting ) {
				Plan::section();
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="earmark_save_setup">
				<?php wp_nonce_field( 'earmark_save_setup' ); ?>

				<section>
					<h2><?php esc_html_e( '1. Connect to earmark', 'earmark-store' ); ?></h2>
					<p><?php esc_html_e( 'earmark puts an inaudible ID into your tracks and keeps a public record of who made them.', 'earmark-store' ); ?>
						<a href="<?php echo esc_url( Settings::api_url() . '/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Sign in on the earmark website, create an API key for a store and copy it here.', 'earmark-store' ); ?></a></p>
					<?php if ( Settings::key_is_constant() ) : ?>
						<p><?php esc_html_e( 'The key is set in wp-config.php.', 'earmark-store' ); ?></p>
					<?php else : ?>
						<p>
							<label for="earmark-key"><?php echo esc_html( $key ? __( 'Replace the key', 'earmark-store' ) : __( 'API key', 'earmark-store' ) ); ?></label>
							<input type="password" id="earmark-key" name="api_key" value="" class="regular-text" autocomplete="off" spellcheck="false" placeholder="emk_…">
						</p>
						<?php if ( $key ) : ?>
							<p class="description">
								<?php
								/* translators: %s: last four characters */
								echo esc_html( sprintf( __( 'A key ending in %s is saved. Leave the field empty to keep it.', 'earmark-store' ), Settings::key_hint() ) );
								?>
								<label><input type="checkbox" name="remove_key" value="1"> <?php esc_html_e( 'Remove the key', 'earmark-store' ); ?></label>
							</p>
						<?php endif; ?>
					<?php endif; ?>
					<p>
						<?php if ( $ok ) : ?>
							<span class="earmark-badge earmark-good"><?php esc_html_e( 'Connected', 'earmark-store' ); ?></span>
						<?php elseif ( $key ) : ?>
							<span class="earmark-badge earmark-bad"><?php esc_html_e( 'Not tested yet, or the last test failed', 'earmark-store' ); ?></span>
						<?php endif; ?>
						<button type="submit" class="button" name="test" value="1"><?php esc_html_e( 'Save and test connection', 'earmark-store' ); ?></button>
					</p>
				</section>

				<section>
					<h2><?php esc_html_e( '2. About you', 'earmark-store' ); ?></h2>
					<p>
						<label for="earmark-artist"><?php esc_html_e( 'Artist name', 'earmark-store' ); ?></label>
						<input type="text" id="earmark-artist" name="artist" maxlength="200" class="regular-text" value="<?php echo esc_attr( $settings['artist'] ); ?>" placeholder="<?php echo esc_attr( Track::site_name() ); ?>">
						<span class="description"><?php esc_html_e( 'Can be changed for single tracks.', 'earmark-store' ); ?></span>
					</p>
					<p>
						<label for="earmark-contact"><?php esc_html_e( 'Public contact (optional)', 'earmark-store' ); ?></label>
						<input type="text" id="earmark-contact" name="contact" maxlength="300" class="regular-text" value="<?php echo esc_attr( $settings['contact'] ); ?>">
						<span class="description"><?php esc_html_e( 'Shown to anyone who looks up one of your tracks at earmark, e.g. an email address or a website.', 'earmark-store' ); ?></span>
					</p>
				</section>

				<section>
					<h2><?php esc_html_e( '3. Licences and prices', 'earmark-store' ); ?></h2>
					<p><?php esc_html_e( 'These are suggested when you add a track. You can change them for every track. Existing tracks stay as they are.', 'earmark-store' ); ?></p>
					<?php
					self::licence_table( $licences, $settings['licences'] );
					?>
					<p class="description"><?php esc_html_e( 'You can add your own licences on the earmark website. They appear here after “Save”.', 'earmark-store' ); ?></p>
				</section>

				<section id="earmark-buyers">
					<h2><?php esc_html_e( '4. What buyers get', 'earmark-store' ); ?></h2>
					<p>
						<label for="earmark-format"><?php esc_html_e( 'File format', 'earmark-store' ); ?></label>
						<select id="earmark-format" name="format">
							<option value="wav" <?php selected( $settings['format'], 'wav' ); ?>><?php esc_html_e( 'WAV (opens everywhere, large)', 'earmark-store' ); ?></option>
							<option value="flac" <?php selected( $settings['format'], 'flac' ); ?>><?php esc_html_e( 'FLAC (same quality, about half the size)', 'earmark-store' ); ?></option>
						</select>
						<span class="description"><?php esc_html_e( 'Applies to files marked from now on.', 'earmark-store' ); ?></span>
					</p>
					<?php if ( Modules::is_on( 'purchase_ids' ) ) : ?>
					<p>
						<label><input type="checkbox" name="personal" value="1" <?php checked( $settings['personal'] ); ?>> <strong><?php esc_html_e( 'Give every buyer a personal copy', 'earmark-store' ); ?></strong></label><br>
						<span class="description"><?php esc_html_e( 'Off: all buyers of a track get the same file, right after payment. On: each buyer gets a file with its own ID, so you can tell which copy turned up somewhere. The buyer waits a few minutes for it. Buyers of a free licence (price 0) always get the shared file, so that robots cannot fill your web space. earmark never learns who the buyer is.', 'earmark-store' ); ?></span>
					</p>
					<?php endif; ?>
				</section>

				<section>
					<h2><?php esc_html_e( '5. Your original files', 'earmark-store' ); ?></h2>
					<?php if ( is_wp_error( $folder ) ) : ?>
						<p><span class="earmark-badge earmark-bad"><?php esc_html_e( 'Not safe yet', 'earmark-store' ); ?></span> <?php echo esc_html( $folder->get_error_message() ); ?></p>
					<?php else : ?>
						<p><span class="earmark-badge earmark-good"><?php esc_html_e( 'Protected', 'earmark-store' ); ?></span> <?php esc_html_e( 'Originals and buyers’ files cannot be opened from the web. Only the marked preview is public. Remember to include this folder in your backups:', 'earmark-store' ); ?><br>
							<code class="earmark-path"><?php echo esc_html( Storage::folder() ); ?></code></p>
					<?php endif; ?>
					<p>
						<label><input type="checkbox" name="delete_on_remove" value="1" <?php checked( $settings['delete_on_remove'] ); ?>> <?php esc_html_e( 'If I delete this plugin, also delete all original audio, buyers’ files, sales data, albums and tags.', 'earmark-store' ); ?></label><br>
						<span class="description"><?php esc_html_e( 'If this is off, they stay on the server and are found again when you reinstall the plugin.', 'earmark-store' ); ?></span>
					</p>
				</section>

				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'earmark-store' ); ?></button>
					<a class="button" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=product&earmark_track=1' ) ); ?>"><?php esc_html_e( 'Add a track', 'earmark-store' ); ?></a>
				</p>
			</form>
			<?php
			if ( ! $waiting ) {
				Plan::section();
			}
			?>
			<section>
				<h2><?php esc_html_e( 'Show your music', 'earmark-store' ); ?></h2>
				<p>
					<?php if ( Catalogue::page_url() ) : ?>
						<a class="button" href="<?php echo esc_url( Catalogue::page_url() ); ?>"><?php esc_html_e( 'Open your music page', 'earmark-store' ); ?></a>
					<?php else : ?>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Looks::PAGE ) ); ?>"><?php esc_html_e( 'Create your music page', 'earmark-store' ); ?></a>
					<?php endif; ?>
				</p>
				<p>
					<?php
					echo wp_kses(
						/* translators: %s: shortcode */
						sprintf( __( 'To show some tracks on another page, add the block “Earmark player” or use the shortcode %s.', 'earmark-store' ), '<code>[earmark_player]</code>' ),
						array( 'code' => array() )
					);
					?>
				</p>
			</section>
		</div>
		<?php
	}

	/**
	 * Checkbox and price per licence; used here and in the track editor.
	 *
	 * @param array $licences Licences by id.
	 * @param array $prices   Chosen: id => price.
	 * @param array $newer    Ids that have a newer version than the one on sale => version number.
	 */
	public static function licence_table( array $licences, array $prices, array $newer = array() ) {
		if ( ! $licences ) {
			echo '<p class="earmark-problem">' . esc_html__( 'The list of licences could not be loaded from earmark. Please reload this page in a few minutes.', 'earmark-store' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped earmark-licence-table"><thead><tr><th scope="col">' . esc_html__( 'Licence', 'earmark-store' ) . '</th><th scope="col">';
		/* translators: %s: currency symbol */
		echo esc_html( sprintf( __( 'Price (%s)', 'earmark-store' ), html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) ) );
		echo '</th></tr></thead><tbody>';
		foreach ( $licences as $id => $licence ) {
			$note = Licences::review_note( $licence );
			$on   = array_key_exists( $id, $prices );
			$url  = Settings::api_url() . '/api/licences/' . $id . '/versions/' . $licence['version'] . '/document';
			echo '<tr><td><label><input type="checkbox" name="earmark_licences[' . esc_attr( $id ) . '][on]" value="1" ' . checked( $on, true, false ) . '> <strong>' . esc_html( $licence['name'] ) . '</strong></label>'
				. '<span class="description">' . esc_html( Licences::line( $licence ) ) . '</span>'
				. ( $note ? '<span class="earmark-badge">' . esc_html( $note ) . '</span> ' : '' )
				. '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Read the text', 'earmark-store' ) . '</a>';
			if ( isset( $newer[ $id ] ) ) {
				/* translators: 1: version on sale, 2: newer version */
				echo '<br><label class="earmark-newer"><input type="checkbox" name="earmark_licences[' . esc_attr( $id ) . '][update]" value="1"> ' . esc_html( sprintf( __( 'You sell version %1$d. Use version %2$d for future sales.', 'earmark-store' ), $licence['version'], $newer[ $id ] ) ) . '</label>';
			}
			/* translators: %s: licence name */
			$label = sprintf( __( 'Price of licence %s', 'earmark-store' ), $licence['name'] );
			echo '</td><td><input type="text" inputmode="decimal" class="wc_input_price small-text" name="earmark_licences[' . esc_attr( $id ) . '][price]" value="' . esc_attr( $on ? wc_format_localized_price( $prices[ $id ] ) : '' ) . '" aria-label="' . esc_attr( $label ) . '"></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Understands "79,50" and "79.50" alike, whatever the shop's number format is (WooCommerce would
	 * read the wrong one as 7950). Returns a decimal string, or '' if it is not a price.
	 *
	 * @param string $input What was typed.
	 */
	public static function parse_price( $input ) {
		$input = preg_replace( '/[\s\x{00A0}\']+/u', '', $input );
		if ( preg_match( '/^\d+([.,]\d{1,2})?$/D', $input ) ) {
			return wc_format_decimal( str_replace( ',', '.', $input ) );
		}
		if ( preg_match( '/^(\d{1,3}(?:([.,])\d{3})(?:\2\d{3})*)(?:(?!\2)[.,](\d{1,2}))?$/D', $input, $m ) ) {
			return wc_format_decimal( str_replace( $m[2], '', $m[1] ) . '.' . ( isset( $m[3] ) ? $m[3] : '0' ) );
		}
		return '';
	}

	/**
	 * Reads the licence table from a submitted form. Nonces are checked by the callers.
	 *
	 * @return array{0: array, 1: string[], 2: string[]} Prices by id, ids to update, problems.
	 */
	public static function read_licence_table() {
		$prices   = array();
		$update   = array();
		$problems = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked by callers; each value is sanitized below.
		$rows = isset( $_POST['earmark_licences'] ) && is_array( $_POST['earmark_licences'] ) ? wp_unslash( $_POST['earmark_licences'] ) : array();
		foreach ( $rows as $id => $row ) {
			if ( ! preg_match( '/^[A-Za-z0-9-]{1,64}$/D', (string) $id ) || ! is_array( $row ) || empty( $row['on'] ) ) {
				continue;
			}
			$input = isset( $row['price'] ) && is_string( $row['price'] ) ? sanitize_text_field( $row['price'] ) : '';
			$price = self::parse_price( $input );
			if ( '' === $price ) {
				$problems[] = __( 'A licence without a valid price is not offered. Enter 0 to give it away for free.', 'earmark-store' );
				continue;
			}
			$prices[ (string) $id ] = $price;
			if ( ! empty( $row['update'] ) ) {
				$update[] = (string) $id;
			}
		}
		return array( $prices, $update, array_unique( $problems ) );
	}

	/**
	 * Sales and tracks that need attention.
	 */
	private static function problems() {
		global $wpdb;
		$tracks = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'failed' LIMIT 50", DB::table( 'tracks' ) ), ARRAY_A );
		$sales  = Sales::problems();
		if ( ! $tracks && ! $sales ) {
			return;
		}
		echo '<section class="earmark-attention"><h2>' . esc_html__( 'Needs your attention', 'earmark-store' ) . '</h2><ul>';
		foreach ( $tracks as $track ) {
			echo '<li><a href="' . esc_url( get_edit_post_link( $track['product_id'] ) ) . '">' . esc_html( Track::title( $track['product_id'] ) ) . '</a>: ' . esc_html( $track['error'] ) . '</li>';
		}
		foreach ( $sales as $sale ) {
			$order = wc_get_order( $sale['order_id'] );
			$url   = $order ? $order->get_edit_order_url() : '';
			/* translators: %s: order number */
			$label = sprintf( __( 'Order %s', 'earmark-store' ), $order ? $order->get_order_number() : $sale['order_id'] );
			echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>, ' . esc_html( $sale['title'] ) . ': ' . esc_html( Sales::admin_state( $sale ) );
			if ( 'failed' === $sale['status'] ) {
				echo ' <a class="button button-small" href="' . esc_url( Sales::retry_url( $sale ) ) . '">' . esc_html__( 'Try again', 'earmark-store' ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ul></section>';
	}

	/**
	 * Saves the setup page.
	 */
	public static function save() {
		check_admin_referer( 'earmark_save_setup' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'earmark-store' ), '', array( 'response' => 403 ) );
		}
		$new_key = '';
		if ( ! Settings::key_is_constant() ) {
			$new_key = isset( $_POST['api_key'] ) ? preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
			if ( ! empty( $_POST['remove_key'] ) ) {
				Settings::save_key( '' );
			} elseif ( $new_key ) {
				Settings::save_key( $new_key );
			}
		}
		list( $prices, , $problems ) = self::read_licence_table();
		if ( Modules::is_on( 'purchase_ids' ) ) { // Otherwise the box is not on the page.
			Settings::save( array( 'personal' => ! empty( $_POST['personal'] ) ) );
		}
		Settings::save(
			array(
				'artist'           => isset( $_POST['artist'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['artist'] ) ), 0, 200 ) : '',
				'contact'          => isset( $_POST['contact'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['contact'] ) ), 0, 300 ) : '',
				'format'           => isset( $_POST['format'] ) && 'flac' === $_POST['format'] ? 'flac' : 'wav',
				'licences'         => $prices,
				'delete_on_remove' => ! empty( $_POST['delete_on_remove'] ),
			)
		);
		Licences::all( true );
		foreach ( $problems as $problem ) {
			self::flash( $problem, 'warning' );
		}
		self::flash( __( 'Settings saved.', 'earmark-store' ) );
		if ( $new_key || ! empty( $_POST['test'] ) ) {
			self::test();
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Tests connection and private folder, and remembers a success for this key (as a hash).
	 */
	private static function test() {
		$result = Api::test();
		Plan::get( true );
		if ( is_wp_error( $result ) ) {
			delete_option( 'earmark_store_tested' );
			self::flash( $result->get_error_message(), 'error' );
		} else {
			update_option( 'earmark_store_tested', array( 'key' => wp_hash( Settings::key() ) ), false );
			Plan::resume();
			self::flash( __( 'The connection to earmark works.', 'earmark-store' ) );
		}
		$folder = Storage::check( true );
		if ( is_wp_error( $folder ) ) {
			self::flash( $folder->get_error_message(), 'error' );
		}
	}
}
