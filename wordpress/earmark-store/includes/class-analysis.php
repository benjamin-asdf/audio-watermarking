<?php
/**
 * Module "Tag suggestions": earmark analyses a track, the producer decides what is published.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Suggestions are kept in a table of their own and shown in the admin area only. Status: running,
 * ready (to be looked at), reviewed, failed.
 */
class Analysis {
	const PAGE     = 'earmark-suggestions';
	const PER_PAGE = 20;

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( 'admin_post_earmark_suggestions', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_earmark_analyse', array( __CLASS__, 'handle_request' ) );
		add_filter( 'bulk_actions-edit-product', array( __CLASS__, 'bulk_action' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( __CLASS__, 'handle_bulk' ), 10, 3 );
	}

	/**
	 * Asks for suggestions in the background. Returns false if the track is not marked yet.
	 *
	 * @param int $product_id Product.
	 */
	public static function request( $product_id ) {
		global $wpdb;
		$track = Track::get( $product_id );
		if ( ! $track || 'ready' !== $track['status'] ) {
			return false;
		}
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (product_id, status, work_id, master, error, result, updated_at) VALUES (%d, 'running', %s, %s, '', '', %d)
				ON DUPLICATE KEY UPDATE status = 'running', work_id = VALUES(work_id), master = VALUES(master), attempts = 0, error = '', updated_at = VALUES(updated_at)",
				DB::table( 'analysis' ),
				$product_id,
				$track['work_id'],
				$track['master'],
				time()
			)
		);
		Analysis_Run::schedule( $product_id );
		return true;
	}

	/**
	 * Tracks for sale that have neither suggestions nor any tags.
	 *
	 * @return int[]
	 */
	private static function untagged() {
		global $wpdb;
		$taxonomies = "'" . implode( "', '", Tags::TAXONOMIES ) . "'";
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT t.product_id FROM %i t LEFT JOIN %i a ON a.product_id = t.product_id
					WHERE t.status = 'ready' AND (a.product_id IS NULL OR a.status = 'failed') AND NOT EXISTS (
						SELECT 1 FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} x ON x.term_taxonomy_id = r.term_taxonomy_id
						WHERE r.object_id = t.product_id AND x.taxonomy IN ($taxonomies)
					) ORDER BY t.product_id DESC", // phpcs:ignore WordPress.DB.PreparedSQL -- fixed names.
					DB::table( 'tracks' ),
					DB::table( 'analysis' )
				)
			)
		);
	}

	/**
	 * Suggestions of a track: bpm, key, tags (category => names); null if there are none.
	 *
	 * @param int $product_id Product.
	 */
	public static function result( $product_id ) {
		$row = DB::row( 'analysis', 'product_id', $product_id );
		return $row ? self::decode( $row['result'] ) : null;
	}

	/**
	 * Reads stored suggestions.
	 *
	 * @param string $json Stored result.
	 */
	private static function decode( $json ) {
		$result = json_decode( $json, true );
		return is_array( $result ) && isset( $result['bpm'], $result['key'], $result['tags'] ) ? $result : null;
	}

	/**
	 * Checks an answer from earmark and brings it into the stored form.
	 *
	 * @param mixed $in Decoded JSON.
	 * @throws Api_Exception If it is no analysis.
	 */
	public static function clean( $in ) {
		if ( ! is_array( $in ) || ! isset( $in['tags'] ) || ! is_array( $in['tags'] ) ) {
			throw new Api_Exception( esc_html__( 'earmark sent an unexpected answer.', 'earmark-store' ) );
		}
		$tags = array_fill_keys( array_keys( Tags::TAXONOMIES ), array() );
		foreach ( $in['tags'] as $tag ) {
			if ( isset( $tag['category'], $tag['tag'] ) && is_string( $tag['category'] ) && isset( $tags[ $tag['category'] ] ) && is_string( $tag['tag'] ) ) {
				$tags[ $tag['category'] ][] = $tag['tag'];
			}
		}
		return array(
			'bpm'  => Tags::parse_bpm( isset( $in['bpm'] ) ? $in['bpm'] : 0 ),
			'key'  => Tags::parse_key( isset( $in['key'] ) ? $in['key'] : '' ),
			'tags' => array_map( array( Tags::class, 'parse_names' ), $tags ),
		);
	}

	/**
	 * The producer has dealt with the suggestions.
	 *
	 * @param int $product_id Product.
	 */
	public static function reviewed( $product_id ) {
		DB::update( 'analysis', array( 'status' => 'reviewed' ), array( 'product_id' => $product_id, 'status' => 'ready' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}

	/**
	 * Removes the suggestions of a track whose audio was replaced or that was deleted.
	 *
	 * @param int $product_id Product.
	 */
	public static function forget( $product_id ) {
		global $wpdb;
		$row = DB::row( 'analysis', 'product_id', $product_id );
		if ( $row ) {
			$wpdb->delete( DB::table( 'analysis' ), array( 'product_id' => $product_id ) );
			if ( $row['job_id'] ) {
				as_schedule_single_action( time(), 'earmark_store_drop_job', array( $row['job_id'] ), Marking::GROUP );
			}
		}
	}

	/**
	 * State of the suggestions in the track box.
	 *
	 * @param int $product_id Product.
	 */
	public static function state_line( $product_id ) {
		$row    = DB::row( 'analysis', 'product_id', $product_id );
		$track  = Track::get( $product_id );
		$button = '';
		if ( ! $row || 'failed' === $row['status'] ) {
			if ( $track && 'ready' === $track['status'] ) {
				$button = ' <a class="button button-small" href="' . esc_url( self::request_url( $product_id ) ) . '">' . esc_html__( 'Suggest tags', 'earmark-store' ) . '</a>';
			}
			$text = $row ? $row['error'] : ( Settings::get( 'ai_auto' ) || $button ? '' : __( 'Suggestions can be requested once the track is marked.', 'earmark-store' ) );
			if ( ! $row && ! $button && Settings::get( 'ai_auto' ) ) {
				$text = __( 'Suggestions for tags, BPM and key appear here a few minutes after the track is marked.', 'earmark-store' );
			}
		} elseif ( 'running' === $row['status'] ) {
			$text = $row['error'] ? $row['error'] . ' ' . __( 'It is tried again automatically.', 'earmark-store' ) : __( 'earmark is listening to the track. Reload this page in a few minutes to see the suggestions.', 'earmark-store' );
		} else {
			$text = __( 'Click a suggestion to take it over. Only what stands in the fields is saved and shown to visitors.', 'earmark-store' );
		}
		if ( $text || $button ) {
			echo '<p class="earmark-suggest-state">' . esc_html( $text ) . $button . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
		}
	}

	/**
	 * Suggested tags of a category as buttons.
	 *
	 * @param array  $result   Suggestions.
	 * @param string $category Category.
	 */
	public static function chips( array $result, $category ) {
		if ( empty( $result['tags'][ $category ] ) ) {
			return;
		}
		echo '<p class="earmark-suggested"><span>' . esc_html__( 'Suggested:', 'earmark-store' ) . '</span> ';
		foreach ( $result['tags'][ $category ] as $name ) {
			/* translators: %s: tag */
			echo '<button type="button" class="earmark-chip" data-earmark-add="' . esc_attr( $name ) . '" aria-label="' . esc_attr( sprintf( __( 'Take over %s', 'earmark-store' ), $name ) ) . '">+ ' . esc_html( $name ) . '</button> ';
		}
		echo '</p>';
	}

	/**
	 * Suggested BPM and key as buttons.
	 *
	 * @param array $result Suggestions.
	 */
	public static function numbers( array $result ) {
		if ( ! $result['bpm'] && ! $result['key'] ) {
			return;
		}
		echo '<p class="earmark-suggested earmark-suggested-numbers"><span>' . esc_html__( 'Suggested:', 'earmark-store' ) . '</span> ';
		if ( $result['bpm'] ) {
			/* translators: %s: number */
			echo '<button type="button" class="earmark-chip" data-earmark-bpm="' . esc_attr( $result['bpm'] ) . '">' . esc_html( sprintf( __( '%s BPM', 'earmark-store' ), $result['bpm'] ) ) . '</button> ';
		}
		if ( $result['key'] ) {
			echo '<button type="button" class="earmark-chip" data-earmark-key="' . esc_attr( $result['key'] ) . '">' . esc_html( Tags::key_label( $result['key'] ) ) . '</button>';
		}
		echo '</p>';
	}

	/**
	 * Link that requests suggestions for one track, or for all without tags.
	 *
	 * @param int $product_id Product, 0 for all.
	 */
	private static function request_url( $product_id = 0 ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=earmark_analyse&product=' . $product_id ), 'earmark_analyse_' . $product_id );
	}

	/**
	 * Handles that link.
	 */
	public static function handle_request() {
		$product_id = isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0;
		check_admin_referer( 'earmark_analyse_' . $product_id );
		if ( ! current_user_can( $product_id ? 'edit_post' : 'edit_others_products', $product_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'earmark-store' ), '', array( 'response' => 403 ) );
		}
		self::flash_requested( count( array_filter( array_map( array( __CLASS__, 'request' ), $product_id ? array( $product_id ) : self::untagged() ) ) ) );
		wp_safe_redirect( $product_id ? get_edit_post_link( $product_id, 'raw' ) : admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Tells how many tracks are on their way.
	 *
	 * @param int $count Number.
	 */
	private static function flash_requested( $count ) {
		if ( $count ) {
			/* translators: %d: number of tracks */
			Admin::flash( sprintf( _n( 'earmark listens to %d track now. The suggestions appear in a few minutes.', 'earmark listens to %d tracks now. The suggestions appear one after the other.', $count, 'earmark-store' ), $count ) );
		} else {
			Admin::flash( __( 'There was no marked track to analyse.', 'earmark-store' ), 'warning' );
		}
	}

	/**
	 * Bulk action in the product list.
	 *
	 * @param array $actions Actions.
	 */
	public static function bulk_action( $actions ) {
		$actions['earmark_analyse'] = __( 'Suggest tags (Earmark)', 'earmark-store' );
		return $actions;
	}

	/**
	 * Handles it; WordPress has checked the nonce.
	 *
	 * @param string $url    Where to go next.
	 * @param string $action Action.
	 * @param int[]  $ids    Products.
	 */
	public static function handle_bulk( $url, $action, $ids ) {
		if ( 'earmark_analyse' !== $action ) {
			return $url;
		}
		$count = 0;
		foreach ( $ids as $id ) {
			$count += current_user_can( 'edit_post', $id ) && self::request( $id ) ? 1 : 0;
		}
		self::flash_requested( $count );
		return $url;
	}

	/**
	 * Number of tracks in a state.
	 *
	 * @param string $status Status.
	 */
	public static function count( $status ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', DB::table( 'analysis' ), $status ) );
	}

	/**
	 * The page: suggestions of many tracks at once.
	 */
	public static function page() {
		global $wpdb;
		Tags::enqueue();
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT a.*, t.preview, t.bpm, t.music_key FROM %i a JOIN %i t ON t.product_id = a.product_id WHERE a.status = 'ready' ORDER BY a.product_id DESC LIMIT %d", DB::table( 'analysis' ), DB::table( 'tracks' ), self::PER_PAGE ), ARRAY_A );
		$ready    = self::count( 'ready' );
		$running  = self::count( 'running' );
		$untagged = count( self::untagged() );
		$failed   = $wpdb->get_results( $wpdb->prepare( "SELECT product_id, error FROM %i WHERE status = 'failed' ORDER BY updated_at DESC LIMIT 10", DB::table( 'analysis' ) ), ARRAY_A );
		?>
		<div class="wrap earmark-setup earmark-review-page">
			<h1><?php esc_html_e( 'Tag suggestions', 'earmark-store' ); ?></h1>
			<p><?php esc_html_e( 'earmark listened to these tracks. Untick what does not fit, then publish. Moods are the least reliable, so they start unticked.', 'earmark-store' ); ?></p>
			<p>
				<?php if ( $running ) : ?>
					<span class="earmark-badge">
						<?php
						/* translators: %d: number of tracks */
						echo esc_html( sprintf( _n( '%d track is being analysed', '%d tracks are being analysed', $running, 'earmark-store' ), $running ) );
						?>
					</span>
				<?php endif; ?>
				<?php if ( $untagged ) : ?>
					<a class="button" href="<?php echo esc_url( self::request_url() ); ?>">
						<?php
						/* translators: %d: number of tracks */
						echo esc_html( sprintf( _n( 'Suggest tags for %d track without tags', 'Suggest tags for %d tracks without tags', $untagged, 'earmark-store' ), $untagged ) );
						?>
					</a>
				<?php endif; ?>
			</p>
			<?php foreach ( $failed as $row ) : ?>
				<p class="earmark-problem"><a href="<?php echo esc_url( get_edit_post_link( $row['product_id'] ) ); ?>"><?php echo esc_html( Track::title( $row['product_id'] ) ); ?></a>: <?php echo esc_html( $row['error'] ); ?></p>
			<?php endforeach; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="earmark_suggestions">
				<?php wp_nonce_field( 'earmark_suggestions' ); ?>
				<?php if ( ! $rows ) : ?>
					<section><p><?php esc_html_e( 'No suggestions are waiting for you.', 'earmark-store' ); ?></p></section>
				<?php else : ?>
					<div class="earmark-reviews">
						<?php array_map( array( __CLASS__, 'review_row' ), $rows ); ?>
					</div>
					<p class="earmark-review-actions">
						<button type="submit" class="button button-primary" name="do" value="publish"><?php esc_html_e( 'Publish for the ticked tracks', 'earmark-store' ); ?></button>
						<button type="submit" class="button" name="do" value="dismiss"><?php esc_html_e( 'Discard for the ticked tracks', 'earmark-store' ); ?></button>
						<?php if ( $ready > count( $rows ) ) : ?>
							<span class="description">
								<?php
								/* translators: %d: number of tracks */
								echo esc_html( sprintf( __( '%d more follow after these.', 'earmark-store' ), $ready - count( $rows ) ) );
								?>
							</span>
						<?php endif; ?>
					</p>
				<?php endif; ?>
				<section>
					<label><input type="checkbox" name="auto" value="1" <?php checked( Settings::get( 'ai_auto' ) ); ?>> <?php esc_html_e( 'Ask for suggestions for every new track', 'earmark-store' ); ?></label>
					<button type="submit" class="button" name="do" value="auto"><?php esc_html_e( 'Save', 'earmark-store' ); ?></button>
					<p class="description"><?php esc_html_e( 'The original audio is sent to earmark once more for this and deleted there right after.', 'earmark-store' ); ?></p>
				</section>
			</form>
		</div>
		<?php
	}

	/**
	 * One track on that page.
	 *
	 * @param array $row Analysis with columns of the track.
	 */
	private static function review_row( array $row ) {
		$id     = (int) $row['product_id'];
		$result = self::decode( $row['result'] );
		if ( ! $result ) {
			return;
		}
		$name  = "earmark_review[$id]";
		$title = Track::title( $id );
		$have  = Tags::of( $id );
		echo '<fieldset class="earmark-review-row"><legend class="screen-reader-text">' . esc_html( $title ) . '</legend>'
			. '<div class="earmark-review-head"><label><input type="checkbox" name="' . esc_attr( $name ) . '[on]" value="1" checked> <strong>' . esc_html( $title ) . '</strong></label>'
			. ' <a href="' . esc_url( get_edit_post_link( $id ) ) . '">' . esc_html__( 'Open', 'earmark-store' ) . '<span class="screen-reader-text"> ' . esc_html( $title ) . '</span></a>'
			. '<audio controls preload="none" src="' . esc_url( Storage::preview_url( $row['preview'] ) ) . '"></audio></div><div class="earmark-review-tags">';
		foreach ( Tags::labels() as $category => $label ) {
			if ( empty( $result['tags'][ $category ] ) ) {
				continue;
			}
			echo '<div role="group" aria-label="' . esc_attr( $label ) . '"><span class="earmark-review-label">' . esc_html( $label ) . '</span> ';
			$there = array_map( 'mb_strtolower', $have[ $category ] );
			foreach ( $result['tags'][ $category ] as $tag ) {
				$on = 'mood' !== $category || in_array( mb_strtolower( $tag ), $there, true );
				echo '<label class="earmark-tick"><input type="checkbox" name="' . esc_attr( $name . "[$category][]" ) . '" value="' . esc_attr( $tag ) . '" ' . checked( $on, true, false ) . '> ' . esc_html( $tag ) . '</label> ';
			}
			echo '</div>';
		}
		echo '</div><div class="earmark-review-numbers">';
		// What the producer has entered before wins over the suggestion.
		Tags::bpm_and_key( $name, "earmark-review-$id", (float) $row['bpm'] > 0 ? (float) $row['bpm'] : $result['bpm'], $row['music_key'] ? $row['music_key'] : $result['key'] );
		echo '</div></fieldset>';
	}

	/**
	 * Publishes or discards the ticked rows.
	 */
	public static function save() {
		check_admin_referer( 'earmark_suggestions' );
		if ( ! current_user_can( 'edit_others_products' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'earmark-store' ), '', array( 'response' => 403 ) );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
		if ( 'auto' === $do ) {
			Settings::save( array( 'ai_auto' => ! empty( $_POST['auto'] ) ) );
			Admin::flash( __( 'Settings saved.', 'earmark-store' ) );
		} elseif ( 'publish' === $do || 'dismiss' === $do ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in Tags::store().
			$rows  = isset( $_POST['earmark_review'] ) && is_array( $_POST['earmark_review'] ) ? wp_unslash( $_POST['earmark_review'] ) : array();
			$count = 0;
			foreach ( $rows as $id => $row ) {
				$id = absint( $id );
				if ( ! is_array( $row ) || empty( $row['on'] ) || ! DB::row( 'analysis', 'product_id', $id ) || ! current_user_can( 'edit_post', $id ) ) {
					continue;
				}
				if ( 'publish' === $do ) {
					Tags::store( $id, $row, true );
				}
				self::reviewed( $id );
				++$count;
			}
			if ( 'publish' === $do ) {
				/* translators: %d: number of tracks */
				$text = _n( 'Tags of %d track published.', 'Tags of %d tracks published.', $count, 'earmark-store' );
			} else {
				/* translators: %d: number of tracks */
				$text = _n( 'Suggestions for %d track discarded.', 'Suggestions for %d tracks discarded.', $count, 'earmark-store' );
			}
			Admin::flash( sprintf( $text, $count ), $count ? 'success' : 'warning' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}
}

/**
 * Background run of one analysis: same steps as marking, but the result is a list of suggestions.
 */
class Analysis_Run extends Marking {
	/**
	 * Table.
	 *
	 * @var string
	 */
	protected static $table = 'analysis';
	/**
	 * Key column.
	 *
	 * @var string
	 */
	protected static $key = 'product_id';
	/**
	 * Status while working.
	 *
	 * @var string
	 */
	protected static $working = 'running';
	/**
	 * Action hook.
	 *
	 * @var string
	 */
	protected static $hook = 'earmark_store_analyse';

	/**
	 * Uses a result that earmark already has, e.g. from a job that was never fetched.
	 *
	 * @param array $row Analysis.
	 * @throws Api_Exception If earmark cannot be asked.
	 */
	protected static function prepare( array $row ) {
		if ( '' !== $row['job_id'] ) {
			return null;
		}
		try {
			$found = Api::call( 'GET', '/api/works/' . $row['work_id'] . '/analysis' );
		} catch ( Api_Exception $e ) {
			if ( 404 === $e->getCode() ) {
				return null;
			}
			throw $e;
		}
		return array(
			'status'   => 'ready',
			'result'   => wp_json_encode( Analysis::clean( $found ) ),
			'attempts' => 0,
			'error'    => '',
		);
	}

	/**
	 * Path for the master; the file name sent is neutral.
	 *
	 * @param array $row Analysis.
	 */
	protected static function job_path( array $row ) {
		$type = Storage::type_of( $row['master'] );
		return '/api/works/' . $row['work_id'] . '/analysis?name=track.' . ( $type ? $type : 'wav' );
	}

	/**
	 * Nothing to renew: the next attempt just asks again.
	 *
	 * @param array $row Analysis.
	 */
	protected static function renew( array $row ) {
		unset( $row );
		return array( 'job_id' => '' );
	}

	/**
	 * The suggestions.
	 *
	 * @param array $row Analysis.
	 * @param array $job Job.
	 */
	protected static function fetch( array $row, array $job ) {
		unset( $row );
		return array( 'result' => wp_json_encode( Analysis::clean( isset( $job['analysis'] ) ? $job['analysis'] : null ) ) );
	}

	/**
	 * No files to remove.
	 *
	 * @param array $columns Result of fetch().
	 */
	protected static function discard( array $columns ) {
		unset( $columns );
	}

	/**
	 * Nothing to do: the suggestions wait on their page.
	 *
	 * @param array|null $row Analysis.
	 */
	protected static function finished( $row ) {
		unset( $row );
	}

	/**
	 * Explains a job that failed at earmark.
	 *
	 * @param string $reason Reason given by earmark, may be ''.
	 */
	protected static function job_failed_text( $reason ) {
		/* translators: %s: reason */
		return trim( sprintf( __( 'This file could not be analysed. %s', 'earmark-store' ), $reason ) );
	}
}
