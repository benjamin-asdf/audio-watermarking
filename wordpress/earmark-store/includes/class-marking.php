<?php
/**
 * Background marking of tracks and of buyers' own copies.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Drives one row (a track or a sale) from "has a master" to "has its marked file":
 * get an ID, submit the master, poll the job, fetch the files, delete the job.
 *
 * Every step stores its result before the next one starts, so a run that dies is continued by the
 * next. Runs are scheduled with Action Scheduler, which comes with WooCommerce.
 */
abstract class Marking {
	const GROUP        = 'earmark-store';
	const RETRY_AFTER  = array( 60, 300, 900, 3600, 10800, 21600 );
	const WAIT_SECONDS = 20;

	/**
	 * Table name, key column, status while working, and hook of the subclass.
	 *
	 * @var string
	 */
	protected static $table = '';
	/**
	 * Key column.
	 *
	 * @var string
	 */
	protected static $key = '';
	/**
	 * Status while working.
	 *
	 * @var string
	 */
	protected static $working = '';
	/**
	 * Action hook.
	 *
	 * @var string
	 */
	protected static $hook = '';

	/**
	 * Makes sure the row has its earmark ID. Returns the changed columns, a delay in seconds to wait
	 * for something else, or null if there is nothing to do.
	 *
	 * @param array $row Row.
	 */
	abstract protected static function prepare( array $row );

	/**
	 * API path that takes the master.
	 *
	 * @param array $row Row.
	 */
	abstract protected static function job_path( array $row );

	/**
	 * Columns that give the row a fresh ID, after earmark refused a job for the present one (409) or
	 * a finished job expired before it was fetched.
	 *
	 * @param array $row Row.
	 */
	abstract protected static function renew( array $row );

	/**
	 * Fetches the finished files and returns the columns to store.
	 *
	 * @param array $row Row.
	 * @param array $job Job from the API.
	 */
	abstract protected static function fetch( array $row, array $job );

	/**
	 * Removes fetched files again, because the row has changed in the meantime.
	 *
	 * @param array $columns Result of fetch().
	 */
	abstract protected static function discard( array $columns );

	/**
	 * Called once after success or final failure.
	 *
	 * @param array $row Row after the change.
	 */
	abstract protected static function finished( array $row );

	/**
	 * What to store when the plan at earmark does not allow the work (HTTP 402); null: it has failed.
	 *
	 * @param array         $row Row.
	 * @param Api_Exception $e   Answer.
	 */
	protected static function limited( array $row, Api_Exception $e ) {
		unset( $row, $e );
		return null;
	}

	/**
	 * Explains a job that failed at earmark.
	 *
	 * @param string $reason Reason given by earmark, may be ''.
	 */
	protected static function job_failed_text( $reason ) {
		/* translators: %s: reason */
		return trim( sprintf( __( 'This file could not be marked. %s', 'earmark-store' ), $reason ) );
	}

	/**
	 * Kinds of background work.
	 */
	private static function classes() {
		$classes = array( Track_Marking::class, Sale_Marking::class );
		if ( Modules::is_on( 'ai' ) ) {
			$classes[] = Analysis_Run::class;
		}
		return $classes;
	}

	/**
	 * Registers the background hooks.
	 */
	public static function hooks() {
		foreach ( self::classes() as $class ) {
			add_action( $class::$hook, array( $class, 'run' ) );
		}
		add_action( 'earmark_store_watch', array( __CLASS__, 'watch' ) );
		add_action( 'earmark_store_drop_job', array( __CLASS__, 'delete_job' ) );
	}

	/**
	 * Schedules the next run; at most one is pending per row.
	 *
	 * @param int $id    Key.
	 * @param int $delay Seconds.
	 */
	public static function schedule( $id, $delay = 0 ) {
		self::schedule_hook( static::$hook, $id, $delay );
	}

	/**
	 * Schedules a hook with one ID as its argument.
	 *
	 * @param string $hook  Hook.
	 * @param int    $id    Argument.
	 * @param int    $delay Seconds.
	 */
	public static function schedule_hook( $hook, $id, $delay = 0 ) {
		$args = array( (int) $id );
		as_unschedule_action( $hook, $args, self::GROUP );
		as_schedule_single_action( time() + $delay, $hook, $args, self::GROUP );
	}

	/**
	 * Starts (again): resets errors and schedules a run right away.
	 *
	 * @param int $id Key.
	 */
	public static function start( $id ) {
		DB::update(
			static::$table,
			array(
				'status'   => static::$working,
				'attempts' => 0,
				'error'    => '',
			),
			array( static::$key => $id )
		);
		static::schedule( $id );
	}

	/**
	 * One background run.
	 *
	 * @param int $id Key.
	 */
	public static function run( $id ) {
		if ( ! DB::lock( static::$table, static::$key, $id ) ) {
			return; // Another run is at it, or the row is gone.
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions -- disabled on some hosts.
		}
		try {
			$again = static::steps( $id );
		} catch ( Api_Exception $e ) {
			$again = static::failed( $id, $e );
		} finally {
			DB::unlock( static::$table, static::$key, $id );
		}
		if ( null !== $again ) {
			static::schedule( $id, $again );
		}
	}

	/**
	 * Works until done or until the job needs more time. Returns the delay for the next run or null.
	 *
	 * @param int $id Key.
	 */
	private static function steps( $id ) {
		$until = time() + self::WAIT_SECONDS;
		while ( true ) {
			$row = DB::row( static::$table, static::$key, $id );
			if ( ! $row || static::$working !== $row['status'] ) {
				return null;
			}
			$prepared = static::prepare( $row );
			if ( is_int( $prepared ) ) {
				return $prepared;
			}
			if ( $prepared ) {
				if ( self::store( $row, $prepared ) && isset( $prepared['status'] ) ) {
					static::finished( DB::row( static::$table, static::$key, $id ) );
				}
				continue;
			}
			if ( '' === $row['job_id'] ) {
				$job = self::submit( $row );
				if ( is_int( $job ) ) {
					return $job;
				}
				if ( empty( $job['id'] ) || ! preg_match( '/^[\w-]{1,64}$/D', (string) $job['id'] ) ) {
					throw new Api_Exception( esc_html__( 'earmark sent an unexpected answer.', 'earmark-store' ) );
				}
				if ( ! self::store( $row, array( 'job_id' => (string) $job['id'] ) ) ) {
					self::delete_job( $job['id'] );
				}
				continue;
			}
			$job = self::job( $row );
			if ( 'done' === $job['status'] ) {
				$columns = self::counted(
					$row,
					static function () use ( $row, $job ) {
						return static::fetch( $row, $job );
					}
				);
				$changes = array(
					'status'   => 'ready',
					'job_id'   => '',
					'attempts' => 0,
					'error'    => '',
				);
				if ( ! self::store( $row, $columns + $changes ) ) {
					static::discard( $columns );
				}
				self::delete_job( $row['job_id'] );
				static::finished( DB::row( static::$table, static::$key, $id ) );
				return null;
			}
			if ( time() >= $until ) {
				return 30;
			}
			sleep( 2 );
		}
	}

	/**
	 * Does something long that the web host may end by killing the process. It counts as an attempt before
	 * it starts, because a killed run cannot count itself; once it has come to an end, the count is
	 * as before. So only killed runs add up here, and errors are counted in failed().
	 *
	 * @param array    $row  Row.
	 * @param callable $work Work.
	 * @throws Api_Exception From the work, or if too many runs were killed.
	 */
	private static function counted( array $row, $work ) {
		$attempts = (int) $row['attempts'];
		if ( $attempts > count( self::RETRY_AFTER ) ) {
			throw new Api_Exception( esc_html__( 'Your web host ended the transfer again and again before it was finished; many hosts stop long requests. Ask your host to allow background requests of 15 minutes, or to run WP-Cron from the command line, where this limit usually does not apply. A smaller file, such as FLAC instead of WAV, helps too. Then try again.', 'earmark-store' ), 0, true );
		}
		self::store( $row, array( 'attempts' => $attempts + 1 ) );
		try {
			$result = $work();
		} catch ( Api_Exception $e ) {
			self::store( $row, array( 'attempts' => $attempts ) );
			throw $e;
		}
		self::store( $row, array( 'attempts' => $attempts ) );
		return $result;
	}

	/**
	 * Uploads the master. One file at a time for the whole shop; earmark also allows an account only
	 * a few open jobs (429). Both mean waiting, not failing: then this returns a delay in seconds.
	 *
	 * @param array $row Row.
	 * @return array|int Job, or seconds to wait.
	 * @throws Api_Exception On any other failure.
	 */
	private static function submit( array $row ) {
		global $wpdb;
		$lock = substr( DB_NAME . '.' . $wpdb->prefix . 'earmark_upload', -64 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return 30;
		}
		try {
			return self::counted(
				$row,
				static function () use ( $row ) {
					return Api::upload( static::job_path( $row ), $row['master'] );
				}
			);
		} catch ( Api_Exception $e ) {
			if ( 429 === $e->getCode() ) {
				return 60;
			}
			if ( 409 === $e->getCode() ) {
				self::store( $row, static::renew( $row ) );
				throw new Api_Exception( esc_html__( 'earmark already has a marking job for this ID. A new ID is requested.', 'earmark-store' ) );
			}
			throw $e;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * State of the row's job.
	 *
	 * @param array $row Row.
	 * @throws Api_Exception If the job failed or cannot be read.
	 */
	private static function job( array $row ) {
		try {
			$job = Api::call( 'GET', '/api/jobs/' . $row['job_id'] );
		} catch ( Api_Exception $e ) {
			if ( 404 !== $e->getCode() ) {
				throw $e;
			}
			// Results are kept for a day. Count it as an attempt, so that this cannot go on forever.
			self::store( $row, array( 'job_id' => '' ) + static::renew( $row ) );
			throw new Api_Exception( esc_html__( 'The marking job has expired and is started again.', 'earmark-store' ) );
		}
		$status = isset( $job['status'] ) ? $job['status'] : '';
		if ( 'failed' === $status ) {
			self::store( $row, array( 'job_id' => '' ) );
			self::delete_job( $row['job_id'] );
			$reason = isset( $job['error'] ) && is_string( $job['error'] ) ? sanitize_text_field( $job['error'] ) : '';
			if ( ! empty( $job['limit'] ) && is_string( $job['limit'] ) ) { // Reached while the job waited.
				throw Api::plan_error( $job['limit'], $reason ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped there.
			}
			$retry = isset( $job['retry'] ) && true === $job['retry']; // A passing cause, e.g. a restart of the server.
			throw new Api_Exception( esc_html( static::job_failed_text( $reason ) ), 0, ! $retry );
		}
		if ( ! in_array( $status, array( 'queued', 'running', 'done' ), true ) ) {
			throw new Api_Exception( esc_html__( 'earmark sent an unexpected answer.', 'earmark-store' ) );
		}
		return $job;
	}

	/**
	 * Stores columns, but only if the row still is what this run started from (not refunded, same master).
	 *
	 * @param array $row     Row as read.
	 * @param array $columns Changes.
	 */
	private static function store( array $row, array $columns ) {
		return 1 === DB::update(
			static::$table,
			$columns + array( 'updated_at' => time() ),
			array(
				static::$key => $row[ static::$key ],
				'status'     => static::$working,
				'master'     => $row['master'],
				'job_id'     => $row['job_id'],
			)
		);
	}

	/**
	 * Records a failure. Returns the delay until the next attempt, or null after the last one.
	 *
	 * @param int           $id Key.
	 * @param Api_Exception $e  Failure.
	 */
	private static function failed( $id, Api_Exception $e ) {
		$row      = DB::row( static::$table, static::$key, $id );
		$attempts = $row ? (int) $row['attempts'] : 0;
		if ( ! $row || static::$working !== $row['status'] ) {
			return null;
		}
		$limited = 402 === $e->getCode() ? static::limited( $row, $e ) : null;
		if ( $limited ) {
			if ( self::store( $row, $limited ) ) {
				static::finished( DB::row( static::$table, static::$key, $id ) );
			}
			return null;
		}
		$final = $e->permanent || $attempts >= count( self::RETRY_AFTER );
		DB::update(
			static::$table,
			array(
				'status'   => $final ? 'failed' : static::$working,
				'attempts' => $attempts + 1,
				'error'    => html_entity_decode( $e->getMessage(), ENT_QUOTES, 'UTF-8' ),
			),
			array(
				static::$key => $id,
				'status'     => static::$working,
			)
		);
		if ( $final ) {
			static::finished( DB::row( static::$table, static::$key, $id ) );
			return null;
		}
		return self::RETRY_AFTER[ $attempts ];
	}

	/**
	 * Deletes a remote job; earmark does so itself after a day if this fails.
	 *
	 * @param string $job_id Job.
	 */
	public static function delete_job( $job_id ) {
		try {
			Api::call( 'DELETE', '/api/jobs/' . $job_id );
		} catch ( Api_Exception $e ) {
			unset( $e );
		}
	}

	/**
	 * Fetches a job file and checks that it is the kind of audio it should be.
	 *
	 * @param string $job_id Job.
	 * @param string $which  marked or preview.
	 * @param array  $types  Accepted types.
	 * @return string Storage name in tmp/.
	 * @throws Api_Exception If it cannot be fetched.
	 */
	protected static function fetch_file( $job_id, $which, array $types ) {
		$tmp = Api::download( "/api/jobs/$job_id/files/$which" );
		if ( ! in_array( Storage::type_of( $tmp ), $types, true ) ) {
			Storage::delete( $tmp );
			throw new Api_Exception( esc_html__( 'earmark sent a file that is not audio.', 'earmark-store' ) );
		}
		return $tmp;
	}

	/**
	 * Every quarter of an hour: picks up rows whose background run died or was never scheduled.
	 */
	public static function watch() {
		global $wpdb;
		foreach ( self::classes() as $class ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT %i FROM %i WHERE status = %s AND locked_until < %d LIMIT 100',
					$class::$key,
					DB::table( $class::$table ),
					$class::$working,
					time()
				)
			);
			foreach ( $ids as $id ) {
				if ( ! as_next_scheduled_action( $class::$hook, array( (int) $id ), self::GROUP ) ) {
					$class::schedule( $id );
				}
			}
		}
		$revoke = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE revoke_state = 'pending' LIMIT 100", DB::table( 'sales' ) ) );
		foreach ( $revoke as $id ) {
			if ( ! as_next_scheduled_action( 'earmark_store_revoke', array( (int) $id ), self::GROUP ) ) {
				self::schedule_hook( 'earmark_store_revoke', $id );
			}
		}
	}
}

/**
 * Marks a track with its work ID and makes the preview.
 */
class Track_Marking extends Marking {
	/**
	 * Table.
	 *
	 * @var string
	 */
	protected static $table = 'tracks';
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
	protected static $working = 'marking';
	/**
	 * Action hook.
	 *
	 * @var string
	 */
	protected static $hook = 'earmark_store_mark_track';

	/**
	 * Registers the work.
	 *
	 * @param array $row Track.
	 * @throws Api_Exception If earmark refuses.
	 */
	protected static function prepare( array $row ) {
		if ( $row['work_id'] ) {
			return null;
		}
		$record = Track::record( $row );
		$work   = Api::call( 'POST', '/api/works', $record );
		if ( empty( $work['work-id'] ) || ! ctype_digit( (string) $work['work-id'] ) ) {
			throw new Api_Exception( esc_html__( 'earmark sent an unexpected answer.', 'earmark-store' ) );
		}
		return array(
			'work_id'       => (string) $work['work-id'],
			'record_sha256' => Track::record_hash( $record ),
		);
	}

	/**
	 * Path for the master.
	 *
	 * @param array $row Track.
	 */
	protected static function job_path( array $row ) {
		return '/api/works/' . $row['work_id'] . '/jobs?' . http_build_query(
			array(
				'name'    => mb_substr( $row['master_name'], -100 ),
				'format'  => Settings::get( 'format' ),
				'preview' => 'true',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * A work that is final takes no second job, so the track is registered again.
	 *
	 * @param array $row Track.
	 */
	protected static function renew( array $row ) {
		return array(
			'work_id'       => '',
			'record_sha256' => '',
		);
	}

	/**
	 * Marked file, preview and peaks.
	 *
	 * @param array $row Track.
	 * @param array $job Job.
	 * @throws Api_Exception If something is missing.
	 */
	protected static function fetch( array $row, array $job ) {
		$marked  = self::fetch_file( $row['job_id'], 'marked', array( 'wav', 'flac' ) );
		$preview = '';
		try {
			$tmp     = self::fetch_file( $row['job_id'], 'preview', array( 'mp3' ) );
			$preview = Storage::publish_preview( $tmp );
			Storage::delete( $tmp );
		} finally {
			if ( ! $preview ) {
				Storage::delete( $marked );
			}
		}
		if ( ! $preview ) {
			throw new Api_Exception( esc_html__( 'The preview could not be saved in the uploads folder.', 'earmark-store' ) );
		}
		$peaks = array();
		foreach ( array_slice( isset( $job['peaks'] ) && is_array( $job['peaks'] ) ? $job['peaks'] : array(), 0, 2000 ) as $peak ) {
			$peaks[] = round( min( 1, max( 0, (float) $peak ) ), 2 );
		}
		return array(
			'marked_format' => Storage::type_of( $marked ),
			'marked'        => Storage::move( $marked, 'files' ),
			'preview'       => $preview,
			'peaks'         => wp_json_encode( $peaks ),
			'duration'      => isset( $job['duration'] ) ? max( 0, (float) $job['duration'] ) : 0,
		);
	}

	/**
	 * The plan has no room: the track waits with its audio and goes on when there is room again.
	 *
	 * @param array         $row Track.
	 * @param Api_Exception $e   Answer.
	 */
	protected static function limited( array $row, Api_Exception $e ) {
		return array(
			'status'   => 'limit',
			'attempts' => 0,
			'error'    => html_entity_decode( $e->getMessage(), ENT_QUOTES, 'UTF-8' ),
		);
	}

	/**
	 * The master was replaced while this ran.
	 *
	 * @param array $columns Result of fetch().
	 */
	protected static function discard( array $columns ) {
		Storage::delete( $columns['marked'] );
		Storage::delete_preview( $columns['preview'] );
	}

	/**
	 * Clears WooCommerce's cached prices, because the track can be bought now.
	 *
	 * @param array|null $row Track.
	 */
	protected static function finished( $row ) {
		if ( $row ) {
			wc_delete_product_transients( $row['product_id'] );
		}
		Plan::forget();
		if ( $row && 'ready' === $row['status'] ) {
			self::schedule_hook( 'earmark_store_record', $row['product_id'] );
			if ( Modules::is_on( 'ai' ) && Settings::get( 'ai_auto' ) ) {
				Analysis::request( $row['product_id'] );
			}
		}
	}
}

/**
 * Gets the buyer's file: the shared marked file, or an own copy with a purchase ID.
 */
class Sale_Marking extends Marking {
	/**
	 * Table.
	 *
	 * @var string
	 */
	protected static $table = 'sales';
	/**
	 * Key column.
	 *
	 * @var string
	 */
	protected static $key = 'id';
	/**
	 * Status while working.
	 *
	 * @var string
	 */
	protected static $working = 'preparing';
	/**
	 * Action hook.
	 *
	 * @var string
	 */
	protected static $hook = 'earmark_store_mark_sale';

	/**
	 * Fetches the licence document, waits for the track if it is being marked, and gets the purchase ID.
	 *
	 * @param array $row Sale.
	 * @throws Api_Exception If something is missing.
	 */
	protected static function prepare( array $row ) {
		if ( 'pending' === $row['revoke_state'] ) {
			return 60; // Paid again: first the old purchase ID is revoked, which then starts this at once.
		}
		$licence = json_decode( $row['licence'], true );
		if ( '' === $row['document'] ) {
			return array( 'document' => Licences::document( $licence ) );
		}
		if ( '' === $row['work_id'] ) {
			$track = Track::get( $row['product_id'] );
			if ( ! $track || 'failed' === $track['status'] ) {
				throw new Api_Exception( esc_html__( 'The track itself is not ready. Fix the track, then try again here.', 'earmark-store' ), 0, true );
			}
			if ( 'ready' !== $track['status'] ) {
				return 120;
			}
			if ( ! $row['personal'] ) {
				return Sales::shared_file( $track );
			}
			return array(
				'work_id' => $track['work_id'],
				'master'  => $track['master'],
			);
		}
		if ( '' === $row['purchase_id'] ) {
			$purchase = Api::call(
				'POST',
				'/api/works/' . $row['work_id'] . '/purchases',
				array(
					'buyer-id' => $row['buyer_id'],
					'licence'  => array(
						'id'      => $licence['id'],
						'version' => $licence['version'],
					),
				)
			);
			if ( empty( $purchase['id'] ) || ! ctype_digit( (string) $purchase['id'] ) ) {
				throw new Api_Exception( esc_html__( 'earmark sent an unexpected answer.', 'earmark-store' ) );
			}
			if ( ! empty( $purchase['revoked'] ) ) {
				throw new Api_Exception( esc_html__( 'This purchase has been revoked at earmark.', 'earmark-store' ), 0, true );
			}
			return array( 'purchase_id' => (string) $purchase['id'] );
		}
		return null;
	}

	/**
	 * Path for the master. The file name sent is neutral.
	 *
	 * @param array $row Sale.
	 */
	protected static function job_path( array $row ) {
		$type = Storage::type_of( $row['master'] );
		return '/api/purchases/' . $row['purchase_id'] . '/jobs?name=track.' . ( $type ? $type : 'wav' ) . '&format=' . Settings::get( 'format' );
	}

	/**
	 * A job for this purchase exists whose number never reached us (e.g. the connection broke at the
	 * end of the upload). The purchase is revoked and replaced by one with a new buyer ID.
	 *
	 * @param array $row Sale.
	 * @throws Api_Exception If the old purchase cannot be revoked now.
	 */
	protected static function renew( array $row ) {
		Api::call( 'POST', '/api/purchases/' . $row['purchase_id'] . '/revoke' );
		return array(
			'purchase_id' => '',
			'buyer_id'    => bin2hex( random_bytes( 16 ) ),
		);
	}

	/**
	 * The buyer's own copy.
	 *
	 * @param array $row Sale.
	 * @param array $job Job.
	 * @throws Api_Exception If there is no room for it.
	 */
	protected static function fetch( array $row, array $job ) {
		$track = Track::get( $row['product_id'] ); // Its marked file is as large as the copy will be.
		if ( ! Storage::has_room( max( Storage::size( $row['master'] ), $track ? Storage::size( $track['marked'] ) : 0 ) ) ) {
			throw new Api_Exception( esc_html__( 'There is not enough free space on your web server for the buyer’s copy.', 'earmark-store' ) );
		}
		$tmp = self::fetch_file( $row['job_id'], 'marked', array( 'wav', 'flac' ) );
		return array(
			'file_format' => Storage::type_of( $tmp ),
			'file'        => Storage::move( $tmp, 'files' ),
		);
	}

	/**
	 * The plan has no purchase IDs: the buyer has paid and gets the track's marked file instead.
	 *
	 * @param array         $row Sale.
	 * @param Api_Exception $e   Answer.
	 */
	protected static function limited( array $row, Api_Exception $e ) {
		$track = Track::get( $row['product_id'] );
		if ( $row['purchase_id'] || ! $track || 'ready' !== $track['status'] ) {
			return null;
		}
		Plan::forget();
		$order = wc_get_order( $row['order_id'] );
		if ( $order ) {
			/* translators: 1: reason, 2: track */
			$order->add_order_note( sprintf( __( 'Earmark: %1$s The buyer of “%2$s” got the file with the track ID instead of a personal copy.', 'earmark-store' ), html_entity_decode( $e->getMessage(), ENT_QUOTES, 'UTF-8' ), $row['title'] ) );
		}
		return array(
			'personal' => 0,
			'attempts' => 0,
			'error'    => '',
		) + Sales::shared_file( $track );
	}

	/**
	 * Refunded while this ran.
	 *
	 * @param array $columns Result of fetch().
	 */
	protected static function discard( array $columns ) {
		Storage::delete( $columns['file'] );
	}

	/**
	 * Tells the buyer or the producer.
	 *
	 * @param array|null $row Sale.
	 */
	protected static function finished( $row ) {
		if ( $row ) {
			Storage::release( $row['master'] );
			Sales::on_finished( $row );
		}
	}
}
