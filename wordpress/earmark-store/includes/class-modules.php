<?php
/**
 * Modules: extras the producer switches on. Watermark, licences, sale and player are no modules.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Registry and page. A module that is off registers no hooks, so its pages and fields are gone; its
 * data stays as it is.
 */
class Modules {
	const PAGE = 'earmark-modules';

	/**
	 * All modules: id => title, text, needs (id of another module), class that has hooks().
	 */
	public static function all() {
		return array(
			'albums'       => array(
				'title' => __( 'Albums and playlists', 'earmark-store' ),
				'text'  => __( 'Pages with a cover, a description and tracks in your order, with “Play all”. An album is a page, not a product: buyers still license single tracks.', 'earmark-store' ),
				'icon'  => 'album',
				'class' => Albums::class,
			),
			'tags'         => array(
				'title' => __( 'Tags and search', 'earmark-store' ),
				'text'  => __( 'Genre, mood, instrument, keywords, BPM and key for every track. Visitors search and filter your music page.', 'earmark-store' ),
				'icon'  => 'search',
				'class' => Tags::class,
			),
			'ai'           => array(
				'title' => __( 'Tag suggestions (AI)', 'earmark-store' ),
				'text'  => __( 'earmark listens to a track and suggests tags, BPM and key. Nothing becomes public until you confirm it.', 'earmark-store' ),
				'icon'  => 'lightbulb',
				'needs' => 'tags',
				'class' => Analysis::class,
			),
			'purchase_ids' => array(
				'title' => __( 'Purchase IDs', 'earmark-store' ),
				'text'  => __( 'Every buyer gets a personal copy with its own ID, so you can tell which copy turned up somewhere. The buyer waits a few minutes for it.', 'earmark-store' ),
				'icon'  => 'id',
			),
		);
	}

	/**
	 * Whether a module is on.
	 *
	 * @param string $id Module.
	 */
	public static function is_on( $id ) {
		return in_array( $id, (array) Settings::get( 'modules' ), true );
	}

	/**
	 * Hooks of the page and of all modules that are on.
	 */
	public static function hooks() {
		add_action( 'admin_post_earmark_module', array( __CLASS__, 'save' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		foreach ( array( 'albums' => Albums::class, 'tags' => Tags::class, 'ai' => Analysis::class ) as $id => $class ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			if ( self::is_on( $id ) ) {
				$class::hooks();
			}
		}
	}

	/**
	 * Switches a module on or off, together with what it needs or what needs it.
	 *
	 * @param string $id Module.
	 * @param bool   $on New state.
	 */
	public static function set( $id, $on ) {
		$all     = self::all();
		$current = array_values( array_intersect( array_keys( $all ), (array) Settings::get( 'modules' ) ) );
		if ( $on ) {
			$current[] = $id;
			if ( isset( $all[ $id ]['needs'] ) ) {
				$current[] = $all[ $id ]['needs'];
			}
		} else {
			$current = array_filter(
				$current,
				static function ( $other ) use ( $id, $all ) {
					return $other !== $id && ( ! isset( $all[ $other ]['needs'] ) || $all[ $other ]['needs'] !== $id );
				}
			);
		}
		Settings::save( array( 'modules' => array_values( array_unique( $current ) ) ) );
		update_option( 'earmark_store_flush', 1 ); // Album addresses come or go with the next request.
	}

	/**
	 * Renews the address rules once after a change.
	 */
	public static function maybe_flush() {
		if ( get_option( 'earmark_store_flush' ) ) {
			delete_option( 'earmark_store_flush' );
			flush_rewrite_rules( false );
		}
	}

	/**
	 * Handles the switch.
	 */
	public static function save() {
		$id = isset( $_POST['module'] ) ? sanitize_key( $_POST['module'] ) : '';
		check_admin_referer( 'earmark_module_' . $id );
		$all = self::all();
		if ( ! current_user_can( Admin::CAPABILITY ) || ! isset( $all[ $id ] ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'earmark-store' ), '', array( 'response' => 403 ) );
		}
		$on = ! empty( $_POST['on'] );
		self::set( $id, $on );
		$title = $all[ $id ]['title'];
		if ( $on ) {
			/* translators: %s: module */
			Admin::flash( sprintf( __( '“%s” is on.', 'earmark-store' ), $title ) );
		} else {
			/* translators: %s: module */
			Admin::flash( sprintf( __( '“%s” is off. Nothing was deleted; everything is back when you switch it on again.', 'earmark-store' ), $title ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Where to go on with a module that is on: list of array( url, text ).
	 *
	 * @param string $id Module.
	 */
	private static function links( $id ) {
		switch ( $id ) {
			case 'albums':
				return array(
					array( admin_url( 'post-new.php?post_type=' . Albums::TYPE ), __( 'Add an album or playlist', 'earmark-store' ) ),
					array( admin_url( 'edit.php?post_type=' . Albums::TYPE ), __( 'All albums and playlists', 'earmark-store' ) ),
				);
			case 'tags':
				return array( array( admin_url( 'edit.php?post_type=product' ), __( 'Open a track to tag it', 'earmark-store' ) ) );
			case 'ai':
				return array( array( admin_url( 'admin.php?page=' . Analysis::PAGE ), __( 'Review suggestions', 'earmark-store' ) ) );
			default:
				return array( array( Admin::url() . '#earmark-buyers', __( 'Settings', 'earmark-store' ) ) );
		}
	}

	/**
	 * The page.
	 */
	public static function page() {
		global $wpdb;
		$marked = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'ready'", DB::table( 'tracks' ) ) );
		$plan   = Plan::get();
		?>
		<div class="wrap earmark-setup">
			<h1><?php esc_html_e( 'Modules', 'earmark-store' ); ?></h1>
			<section class="earmark-core">
				<h2><?php esc_html_e( 'Your store: watermark and licences', 'earmark-store' ); ?> <span class="earmark-badge earmark-good"><?php esc_html_e( 'Always on', 'earmark-store' ); ?></span></h2>
				<p><?php esc_html_e( 'Every track carries an inaudible ID and is sold with a licence. Wherever a file turns up, the ID leads back to you and to what the buyer may do with it. The player, the sale and the downloads belong to it.', 'earmark-store' ); ?></p>
				<p>
					<strong>
						<?php
						/* translators: %d: number of tracks */
						echo esc_html( sprintf( _n( '%d track is marked and for sale.', '%d tracks are marked and for sale.', $marked, 'earmark-store' ), $marked ) );
						?>
					</strong>
					<a href="<?php echo esc_url( Admin::url() ); ?>"><?php esc_html_e( 'Licences and prices', 'earmark-store' ); ?></a>
				</p>
			</section>
			<p><?php esc_html_e( 'Add what you need. Switching a module off only hides it; your data stays.', 'earmark-store' ); ?></p>
			<div class="earmark-modules">
				<?php foreach ( self::all() as $id => $module ) : ?>
					<?php $on = self::is_on( $id ); ?>
					<section class="earmark-module<?php echo $on ? ' is-on' : ''; ?>">
						<h2><span class="dashicons dashicons-<?php echo esc_attr( $module['icon'] ); ?>" aria-hidden="true"></span> <?php echo esc_html( $module['title'] ); ?>
							<?php if ( $on ) : ?>
								<span class="earmark-badge earmark-good"><?php esc_html_e( 'On', 'earmark-store' ); ?></span>
							<?php endif; ?>
						</h2>
						<p><?php echo esc_html( $module['text'] ); ?></p>
						<?php if ( 'ai' === $id && ! self::is_on( 'tags' ) ) : ?>
							<p class="description"><?php esc_html_e( 'Also switches on “Tags and search”.', 'earmark-store' ); ?></p>
						<?php elseif ( 'tags' === $id && self::is_on( 'ai' ) ) : ?>
							<p class="description"><?php esc_html_e( 'Switching this off also switches off the suggestions.', 'earmark-store' ); ?></p>
						<?php elseif ( 'purchase_ids' === $id && $plan && $plan['enforced'] && ! $plan['purchase_ids'] ) : ?>
							<p class="earmark-problem"><?php esc_html_e( 'Your earmark plan does not include purchase IDs. Buyers get the track’s marked file instead.', 'earmark-store' ); ?></p>
						<?php endif; ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="earmark_module">
							<input type="hidden" name="module" value="<?php echo esc_attr( $id ); ?>">
							<?php wp_nonce_field( 'earmark_module_' . $id, '_wpnonce', false ); ?>
							<?php if ( $on ) : ?>
								<?php foreach ( self::links( $id ) as $i => list( $url, $text ) ) : ?>
									<a class="button<?php echo $i ? '' : ' button-primary'; ?>" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $text ); ?></a>
								<?php endforeach; ?>
								<button type="submit" class="button-link earmark-off"><?php esc_html_e( 'Switch off', 'earmark-store' ); ?><span class="screen-reader-text"> <?php echo esc_html( $module['title'] ); ?></span></button>
							<?php else : ?>
								<button type="submit" class="button button-primary" name="on" value="1"><?php esc_html_e( 'Switch on', 'earmark-store' ); ?><span class="screen-reader-text"> <?php echo esc_html( $module['title'] ); ?></span></button>
							<?php endif; ?>
						</form>
					</section>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}
}
