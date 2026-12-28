<?php
/**
 * The producer's plan at earmark: what is included and how much of it is used.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the plan and lets tracks go on that waited for room in it.
 */
class Plan {
	const OPTION = 'earmark_store_plan';

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'admin_post_earmark_continue', array( __CLASS__, 'handle_continue' ) );
	}

	/**
	 * The plan, or null if earmark cannot tell: name, enforced, used, limit (null: none), purchase_ids.
	 *
	 * @param bool $refresh Ask earmark even if the last answer is fresh.
	 */
	public static function get( $refresh = false ) {
		$cache = get_option( self::OPTION );
		if ( ! $refresh && isset( $cache['at'] ) && $cache['at'] > time() - 600 ) {
			return $cache['plan'];
		}
		if ( '' === Settings::key() ) {
			return null;
		}
		$plan = null;
		try {
			$in = Api::call( 'GET', '/api/me/plan' );
			if ( isset( $in['plan'] ) && is_string( $in['plan'] ) ) {
				$works = isset( $in['works'] ) && is_array( $in['works'] ) ? $in['works'] : array();
				$plan  = array(
					'name'         => sanitize_text_field( $in['plan'] ),
					'enforced'     => ! empty( $in['enforced'] ),
					'used'         => isset( $works['used'] ) ? absint( $works['used'] ) : 0,
					'limit'        => isset( $works['limit'] ) ? absint( $works['limit'] ) : null,
					'purchase_ids' => ! empty( $in['purchase-ids'] ),
				);
			}
		} catch ( Api_Exception $e ) {
			unset( $e ); // Not worth a message: the connection test reports problems, marking its own.
		}
		update_option( self::OPTION, array( 'at' => time(), 'plan' => $plan ), false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		return $plan;
	}

	/**
	 * The usage has changed; ask again next time.
	 */
	public static function forget() {
		delete_option( self::OPTION );
	}

	/**
	 * Products whose marking waits for room in the plan, oldest first.
	 *
	 * @return int[]
	 */
	public static function waiting() {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT product_id FROM %i WHERE status = 'limit' ORDER BY product_id", DB::table( 'tracks' ) ) ) );
	}

	/**
	 * Starts as many waiting tracks as the plan has room for. Returns their number.
	 */
	public static function resume() {
		$waiting = self::waiting();
		$plan    = $waiting ? self::get( true ) : null;
		if ( ! $plan ) {
			return 0;
		}
		$room    = $plan['enforced'] && null !== $plan['limit'] ? max( 0, $plan['limit'] - $plan['used'] ) : count( $waiting );
		$waiting = array_slice( $waiting, 0, $room );
		foreach ( $waiting as $id ) {
			Track_Marking::start( $id );
		}
		return count( $waiting );
	}

	/**
	 * Button "Continue now".
	 */
	public static function handle_continue() {
		check_admin_referer( 'earmark_continue' );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'earmark-store' ), '', array( 'response' => 403 ) );
		}
		$started = self::resume();
		if ( $started ) {
			/* translators: %d: number of tracks */
			Admin::flash( sprintf( _n( '%d track is being marked now.', '%d tracks are being marked now.', $started, 'earmark-store' ), $started ) );
		} else {
			Admin::flash( __( 'Your plan still has no room for more marked tracks.', 'earmark-store' ), 'warning' );
		}
		wp_safe_redirect( Admin::url() );
		exit;
	}

	/**
	 * Section of the setup page.
	 */
	public static function section() {
		$plan    = self::get();
		$waiting = count( self::waiting() );
		if ( ! $plan && ! $waiting ) {
			return;
		}
		echo '<section id="earmark-plan"' . ( $waiting ? ' class="earmark-attention"' : '' ) . '><h2>' . esc_html__( 'Your earmark plan', 'earmark-store' );
		if ( $plan ) {
			echo ' <span class="earmark-badge">' . esc_html( ucfirst( $plan['name'] ) ) . '</span></h2>';
			$limited = $plan['enforced'] && null !== $plan['limit'];
			if ( ! $limited ) {
				/* translators: %d: number of tracks */
				$text = sprintf( _n( '%d marked track.', '%d marked tracks.', $plan['used'], 'earmark-store' ), $plan['used'] );
			} else {
				/* translators: 1: used, 2: allowed number */
				$text = sprintf( __( '%1$d of %2$d marked tracks used.', 'earmark-store' ), $plan['used'], $plan['limit'] );
			}
			echo '<p>' . ( $limited ? '<label for="earmark-usage">' . esc_html( $text ) . '</label>' : esc_html( $text ) );
			if ( $limited ) {
				echo '<br><progress id="earmark-usage" max="' . (int) max( 1, $plan['limit'] ) . '" value="' . (int) min( $plan['used'], $plan['limit'] ) . '"></progress>';
			}
			echo '</p><p>' . esc_html( $plan['purchase_ids'] ? __( 'Purchase IDs: included.', 'earmark-store' ) : __( 'Purchase IDs: not included.', 'earmark-store' ) );
			if ( ! $plan['enforced'] ) {
				echo ' ' . esc_html__( 'The limits are not switched on at the moment, so nothing is refused.', 'earmark-store' );
			}
			echo '</p>';
		} else {
			echo '</h2>';
		}
		if ( $waiting ) {
			/* translators: %d: number of tracks */
			echo '<p class="earmark-problem">' . esc_html( sprintf( _n( '%d track is waiting for room in your plan.', '%d tracks are waiting for room in your plan.', $waiting, 'earmark-store' ), $waiting ) ) . '</p>'
				. '<p>' . esc_html__( 'Their audio, licences and prices are saved here. Marking goes on by itself, at the latest a day after your plan has room again, or right away with this button. Tracks that are already marked stay for sale.', 'earmark-store' ) . '</p>'
				. '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=earmark_continue' ), 'earmark_continue' ) ) . '">' . esc_html__( 'Continue now', 'earmark-store' ) . '</a> '
				. '<a href="' . esc_url( Settings::api_url() . '/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Your account at earmark', 'earmark-store' ) . '</a></p>';
		}
		echo '</section>';
	}
}
