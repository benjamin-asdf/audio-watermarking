<?php
/**
 * Looks: three designs over the same markup, with adjustable colours, font and corners.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * A look is a CSS class plus a few variables (assets/store.css). Changes are kept per look.
 */
class Looks {
	const PAGE   = 'earmark-look';
	const COLORS = array( 'bg', 'surface', 'text', 'accent' );

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'admin_post_earmark_save_look', array( __CLASS__, 'save' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_preview' ), 1 );
	}

	/**
	 * The looks with their own values.
	 */
	public static function all() {
		return array(
			'catalogue' => array(
				'title'   => __( 'Catalogue', 'earmark-store' ),
				'about'   => __( 'Dark. Filters on the left, covers and tracks on the right. For many tracks.', 'earmark-store' ),
				'bg'      => '#0e1113',
				'surface' => '#1b2024',
				'text'    => '#eceff1',
				'accent'  => '#f2b441',
				'font'    => 'sans',
				'radius'  => 4,
			),
			'beats'     => array(
				'title'   => __( 'Beat store', 'earmark-store' ),
				'about'   => __( 'Light and dense. Waveform, BPM, key and price in every row.', 'earmark-store' ),
				'bg'      => '#f2f4f8',
				'surface' => '#ffffff',
				'text'    => '#161a22',
				'accent'  => '#4338ca',
				'font'    => 'sans',
				'radius'  => 10,
			),
			'artist'    => array(
				'title'   => __( 'Artist', 'earmark-store' ),
				'about'   => __( 'Your newest album large, few words. For small catalogues.', 'earmark-store' ),
				'bg'      => '#e4e6e1',
				'surface' => '#f3f4f1',
				'text'    => '#141614',
				'accent'  => '#141614',
				'font'    => 'serif',
				'radius'  => 0,
			),
		);
	}

	/**
	 * Fonts that every visitor has; nothing is loaded from elsewhere.
	 */
	public static function fonts() {
		return array(
			'theme'     => array( __( 'As in your theme', 'earmark-store' ), 'inherit' ),
			'sans'      => array( __( 'Plain', 'earmark-store' ), 'system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif' ),
			'condensed' => array( __( 'Narrow', 'earmark-store' ), '"Avenir Next Condensed", "Roboto Condensed", "Arial Narrow", "Liberation Sans Narrow", sans-serif' ),
			'serif'     => array( __( 'Serif', 'earmark-store' ), 'Charter, "Bitstream Charter", "Sitka Text", Cambria, Georgia, serif' ),
			'mono'      => array( __( 'Typewriter', 'earmark-store' ), 'ui-monospace, "Cascadia Code", Menlo, Consolas, "Liberation Mono", monospace' ),
		);
	}

	/**
	 * Id of a look, falling back to the store's one.
	 *
	 * @param string $id Wanted look or ''.
	 */
	public static function pick( $id = '' ) {
		$all = self::all();
		$own = Settings::get( 'look' );
		return isset( $all[ $id ] ) ? $id : ( isset( $all[ $own ] ) ? $own : 'catalogue' );
	}

	/**
	 * Values of a look including the producer's changes.
	 *
	 * @param string $id Look.
	 */
	public static function values( $id ) {
		$custom = Settings::get( 'look_custom' );
		$custom = is_array( $custom ) && isset( $custom[ $id ] ) && is_array( $custom[ $id ] ) ? $custom[ $id ] : array();
		return array_merge( self::all()[ $id ], $custom );
	}

	/**
	 * CSS variables of a set of values.
	 *
	 * @param array $values Values.
	 */
	public static function css( array $values ) {
		$fonts = self::fonts();
		$css   = '';
		foreach ( self::COLORS as $name ) {
			$css .= '--earmark-' . $name . ':' . $values[ $name ] . ';';
		}
		return $css . '--earmark-on-accent:' . self::on( $values['accent'] ) . ';--earmark-radius:' . (int) $values['radius'] . 'px;--earmark-font:'
			. $fonts[ isset( $fonts[ $values['font'] ] ) ? $values['font'] : 'sans' ][1] . ';';
	}

	/**
	 * Attributes for the outermost element of everything the store shows.
	 *
	 * @param string $id      Look or '' for the store's one.
	 * @param string $classes More classes.
	 */
	public static function attributes( $id = '', $classes = '' ) {
		$id = self::pick( $id );
		return 'class="' . esc_attr( trim( "earmark-store earmark-look-$id $classes" ) ) . '" style="' . esc_attr( self::css( self::values( $id ) ) ) . '"';
	}

	/**
	 * Relative luminance of a colour (WCAG).
	 *
	 * @param string $hex Colour, #rrggbb.
	 */
	private static function luminance( $hex ) {
		$sum = 0;
		foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
			$c    = hexdec( substr( $hex, 1 + 2 * $i, 2 ) ) / 255;
			$sum += $weight * ( $c <= 0.04045 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 ) );
		}
		return $sum;
	}

	/**
	 * Contrast of two colours, 1 to 21.
	 *
	 * @param string $a Colour.
	 * @param string $b Colour.
	 */
	public static function contrast( $a, $b ) {
		$a = self::luminance( $a );
		$b = self::luminance( $b );
		return ( max( $a, $b ) + 0.05 ) / ( min( $a, $b ) + 0.05 );
	}

	/**
	 * Text colour on a button: whatever of black and white is easier to read.
	 *
	 * @param string $hex Button colour.
	 */
	public static function on( $hex ) {
		return self::contrast( $hex, '#000000' ) > self::contrast( $hex, '#ffffff' ) ? '#000000' : '#ffffff';
	}

	/**
	 * What is hard to read in a set of values.
	 *
	 * @param array $values Values.
	 * @return string[]
	 */
	public static function problems( array $values ) {
		$problems = array();
		if ( min( self::contrast( $values['text'], $values['bg'] ), self::contrast( $values['text'], $values['surface'] ) ) < 7 ) {
			$problems[] = __( 'The text is hard to read on this background. Choose colours that differ more.', 'earmark-store' );
		}
		if ( min( self::contrast( $values['accent'], $values['bg'] ), self::contrast( $values['accent'], $values['surface'] ) ) < 3 ) {
			$problems[] = __( 'Buttons hardly stand out from this background. Choose another button colour.', 'earmark-store' );
		}
		return $problems;
	}

	/**
	 * Brings submitted values into a safe form; what is missing or wrong stays as the look has it.
	 *
	 * @param string $id Look.
	 * @param array  $in Submitted values.
	 */
	public static function clean( $id, array $in ) {
		$own    = self::all()[ $id ];
		$values = $own;
		foreach ( self::COLORS as $name ) {
			$color = isset( $in[ $name ] ) && is_string( $in[ $name ] ) ? strtolower( $in[ $name ] ) : '';
			if ( preg_match( '/^#[0-9a-f]{6}$/D', $color ) ) {
				$values[ $name ] = $color;
			}
		}
		if ( isset( $in['font'] ) && is_string( $in['font'] ) && isset( self::fonts()[ $in['font'] ] ) ) {
			$values['font'] = $in['font'];
		}
		if ( isset( $in['radius'] ) && is_numeric( $in['radius'] ) ) {
			$values['radius'] = min( 24, max( 0, (int) $in['radius'] ) );
		}
		return $values;
	}

	/**
	 * Saves the page.
	 */
	public static function save() {
		check_admin_referer( 'earmark_save_look' );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'earmark-store' ), '', array( 'response' => 403 ) );
		}
		if ( isset( $_POST['create_page'] ) ) {
			Catalogue::create_page();
		} else {
			$all  = self::all();
			$look = isset( $_POST['look'] ) ? sanitize_key( $_POST['look'] ) : '';
			$look = isset( $all[ $look ] ) ? $look : 'catalogue';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in clean().
			$in     = isset( $_POST['values'] ) && is_array( $_POST['values'] ) ? wp_unslash( $_POST['values'] ) : array();
			$custom = (array) Settings::get( 'look_custom' );
			foreach ( $all as $id => $own ) {
				if ( isset( $in[ $id ] ) && is_array( $in[ $id ] ) ) {
					$custom[ $id ] = array_diff_assoc( array_intersect_key( self::clean( $id, $in[ $id ] ), array_flip( array_merge( self::COLORS, array( 'font', 'radius' ) ) ) ), $own );
				}
			}
			$custom = array_filter( $custom );
			Settings::save( array( 'look' => $look, 'look_custom' => $custom ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			foreach ( self::problems( self::values( $look ) ) as $problem ) {
				Admin::flash( $problem, 'warning' );
			}
			Admin::flash( __( 'Look saved.', 'earmark-store' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Address of the preview.
	 *
	 * @param string $id Look.
	 */
	private static function preview_url( $id ) {
		return add_query_arg( array( 'earmark_look_preview' => $id ), home_url( '/' ) );
	}

	/**
	 * Shows the store in a look that is not saved yet, only to the producer, in the frame of the page.
	 */
	public static function maybe_preview() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- shows public tracks only.
		$id = isset( $_GET['earmark_look_preview'] ) ? sanitize_key( $_GET['earmark_look_preview'] ) : '';
		if ( ! $id || ! current_user_can( Admin::CAPABILITY ) ) {
			return;
		}
		show_admin_bar( false );
		nocache_headers();
		$html = Catalogue::html( array( 'look' => self::pick( $id ) ) );
		if ( ! $html ) {
			$html = '<p style="padding:2em">' . esc_html__( 'The preview appears here as soon as your first track is marked.', 'earmark-store' ) . '</p>';
		}
		echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . esc_html__( 'Preview', 'earmark-store' ) . '</title>'; // phpcs:ignore WordPress.Security.EscapeOutput
		wp_print_styles( array( 'earmark-store' ) );
		echo '<style>body{margin:0}.earmark-store{pointer-events:none;min-height:100vh}</style></head><body><div class="earmark-page">' . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in html().
		wp_print_scripts( array( 'earmark-store-player' ) );
		echo '</body></html>';
		exit;
	}

	/**
	 * The page.
	 */
	public static function page() {
		$current = self::pick();
		$page    = Catalogue::page_url();
		wp_enqueue_script( 'earmark-store-looks', plugins_url( 'assets/looks.js', EARMARK_STORE_FILE ), array(), EARMARK_STORE_VERSION, true );
		wp_localize_script(
			'earmark-store-looks',
			'earmarkLooks',
			array(
				'fonts'   => wp_list_pluck( self::fonts(), 1 ),
				'text'    => __( 'The text is hard to read on this background. Choose colours that differ more.', 'earmark-store' ),
				'buttons' => __( 'Buttons hardly stand out from this background. Choose another button colour.', 'earmark-store' ),
			)
		);
		$labels = array(
			'bg'      => __( 'Background', 'earmark-store' ),
			'surface' => __( 'Boxes', 'earmark-store' ),
			'text'    => __( 'Text', 'earmark-store' ),
			'accent'  => __( 'Buttons and waveform', 'earmark-store' ),
		);
		?>
		<div class="wrap earmark-setup earmark-look-page">
			<h1><?php esc_html_e( 'Look', 'earmark-store' ); ?></h1>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="earmark_save_look">
				<?php wp_nonce_field( 'earmark_save_look' ); ?>
				<section class="earmark-music-page">
					<h2><?php esc_html_e( 'Your music page', 'earmark-store' ); ?></h2>
					<?php if ( $page ) : ?>
						<p><a class="button" href="<?php echo esc_url( $page ); ?>"><?php esc_html_e( 'Open the page', 'earmark-store' ); ?></a>
							<a href="<?php echo esc_url( get_edit_post_link( Settings::get( 'music_page' ) ) ); ?>"><?php esc_html_e( 'Edit title and address', 'earmark-store' ); ?></a></p>
					<?php else : ?>
						<p><?php esc_html_e( 'One page with all your tracks, ready to be linked from your menu.', 'earmark-store' ); ?></p>
						<p><button type="submit" class="button button-primary" name="create_page" value="1"><?php esc_html_e( 'Create my music page', 'earmark-store' ); ?></button></p>
					<?php endif; ?>
				</section>
				<div class="earmark-look-columns">
					<section class="earmark-look-form">
						<h2><?php esc_html_e( 'Choose a look', 'earmark-store' ); ?></h2>
						<?php foreach ( self::all() as $id => $look ) : ?>
							<?php $values = self::values( $id ); ?>
							<div class="earmark-look" data-look="<?php echo esc_attr( $id ); ?>" data-preview="<?php echo esc_url( self::preview_url( $id ) ); ?>">
								<label class="earmark-look-choice"><input type="radio" name="look" value="<?php echo esc_attr( $id ); ?>" <?php checked( $id, $current ); ?>>
									<span class="earmark-swatches" aria-hidden="true">
										<?php foreach ( self::COLORS as $name ) : ?>
											<span style="background:<?php echo esc_attr( $values[ $name ] ); ?>"></span>
										<?php endforeach; ?>
									</span>
									<strong><?php echo esc_html( $look['title'] ); ?></strong> <span class="description"><?php echo esc_html( $look['about'] ); ?></span></label>
								<div class="earmark-look-values">
									<?php foreach ( $labels as $name => $label ) : ?>
										<p><label><input type="color" name="values[<?php echo esc_attr( "$id][$name" ); ?>]" data-name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $values[ $name ] ); ?>" data-default="<?php echo esc_attr( $look[ $name ] ); ?>"> <?php echo esc_html( $label ); ?></label></p>
									<?php endforeach; ?>
									<p><label><?php esc_html_e( 'Font', 'earmark-store' ); ?>
										<select name="values[<?php echo esc_attr( $id ); ?>][font]" data-name="font" data-default="<?php echo esc_attr( $look['font'] ); ?>">
											<?php foreach ( self::fonts() as $font => list( $label ) ) : ?>
												<option value="<?php echo esc_attr( $font ); ?>" <?php selected( $values['font'], $font ); ?>><?php echo esc_html( $label ); ?></option>
											<?php endforeach; ?>
										</select></label></p>
									<p><label><?php esc_html_e( 'Corners', 'earmark-store' ); ?>
										<input type="range" min="0" max="24" name="values[<?php echo esc_attr( $id ); ?>][radius]" data-name="radius" value="<?php echo esc_attr( $values['radius'] ); ?>" data-default="<?php echo esc_attr( $look['radius'] ); ?>"></label></p>
									<p><button type="button" class="button-link earmark-look-reset"><?php esc_html_e( 'Back to the original colours', 'earmark-store' ); ?></button></p>
								</div>
							</div>
						<?php endforeach; ?>
						<p class="earmark-problem" id="earmark-look-problem" role="status"></p>
						<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'earmark-store' ); ?></button></p>
					</section>
					<section class="earmark-look-preview">
						<h2><?php esc_html_e( 'Preview', 'earmark-store' ); ?></h2>
						<p>
							<button type="button" class="button" data-width="1300" aria-pressed="true"><?php esc_html_e( 'Computer', 'earmark-store' ); ?></button>
							<button type="button" class="button" data-width="390" aria-pressed="false"><?php esc_html_e( 'Phone', 'earmark-store' ); ?></button>
						</p>
						<div class="earmark-frame"><iframe title="<?php esc_attr_e( 'Preview', 'earmark-store' ); ?>" src="<?php echo esc_url( self::preview_url( $current ) ); ?>" tabindex="-1"></iframe></div>
					</section>
				</div>
			</form>
		</div>
		<?php
	}
}
