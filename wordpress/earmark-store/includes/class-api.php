<?php
/**
 * Client for the earmark API (API-store.md).
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * A failed call. "Permanent" means that repeating it unchanged cannot help.
 */
class Api_Exception extends \Exception {
	/**
	 * Whether a retry is pointless.
	 *
	 * @var bool
	 */
	public $permanent;

	/**
	 * Which limit of the plan was hit (HTTP 402): works, purchase-ids or ''.
	 *
	 * @var string
	 */
	public $limit = '';

	/**
	 * Constructor.
	 *
	 * @param string $message   For the producer.
	 * @param int    $status    HTTP status, 0 if there was no answer.
	 * @param bool   $permanent Whether a retry is pointless.
	 */
	public function __construct( $message, $status = 0, $permanent = false ) {
		parent::__construct( $message, $status );
		$this->permanent = $permanent;
	}
}

/**
 * All calls to earmark. Never receives or sends anything about a buyer except the random buyer ID.
 */
class Api {
	/**
	 * JSON call. Returns the decoded body.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path below the base URL, e.g. /api/works.
	 * @param array|null $body   JSON body.
	 * @param bool       $auth   Send the API key.
	 * @throws Api_Exception On any failure.
	 */
	public static function call( $method, $path, $body = null, $auth = true ) {
		$args = array(
			'method'  => $method,
			'timeout' => 30,
		);
		if ( null !== $body ) {
			$args['body']    = wp_json_encode( $body );
			$args['headers'] = array( 'Content-Type' => 'application/json' );
		}
		$response = self::send( $path, $args, $auth );
		$data     = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Raw body of a public document.
	 *
	 * @param string $path Path.
	 * @throws Api_Exception On any failure.
	 */
	public static function raw( $path ) {
		return wp_remote_retrieve_body( self::send( $path, array( 'timeout' => 60 ), false ) );
	}

	/**
	 * Sends a private file as the request body, streamed from disk.
	 *
	 * @param string $path Path.
	 * @param string $file Storage name.
	 * @throws Api_Exception On any failure.
	 */
	public static function upload( $path, $file ) {
		$handle = Storage::open( $file );
		if ( ! $handle ) {
			throw new Api_Exception( esc_html__( 'The original audio file is missing. Please upload it again.', 'earmark-store' ), 0, true );
		}
		$size      = Storage::size( $file );
		$configure = static function ( $curl ) use ( $handle, $size ) {
			curl_setopt( $curl, CURLOPT_UPLOAD, true );
			curl_setopt( $curl, CURLOPT_CUSTOMREQUEST, 'POST' );
			curl_setopt( $curl, CURLOPT_INFILE, $handle );
			curl_setopt( $curl, CURLOPT_INFILESIZE, $size );
		};
		try {
			$response = self::send(
				$path,
				array(
					'method'  => 'POST',
					'timeout' => 1200,
					'headers' => array( 'Content-Type' => 'application/octet-stream' ),
				),
				true,
				$configure
			);
		} finally {
			fclose( $handle );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Downloads a job's file straight into a new private file and returns its storage name.
	 *
	 * @param string $path Path.
	 * @throws Api_Exception On any failure.
	 */
	public static function download( $path ) {
		$name   = Storage::new_name( 'tmp' );
		$handle = Storage::create( $name );
		if ( ! $handle ) {
			throw new Api_Exception( esc_html__( 'The private folder cannot be written to.', 'earmark-store' ) );
		}
		$written   = 0;
		$configure = static function ( $curl ) use ( $handle, &$written ) {
			curl_setopt(
				$curl,
				CURLOPT_WRITEFUNCTION,
				static function ( $curl, $chunk ) use ( $handle, &$written ) {
					if ( 200 !== curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ) ) {
						return strlen( $chunk );
					}
					$bytes    = (int) fwrite( $handle, $chunk );
					$written += $bytes;
					return $bytes;
				}
			);
		};
		$failed = true;
		try {
			$response = self::send( $path, array( 'timeout' => 1200 ), true, $configure );
			$expected = wp_remote_retrieve_header( $response, 'content-length' );
			if ( 0 === $written || ( '' !== $expected && ! wp_remote_retrieve_header( $response, 'content-encoding' ) && (int) $expected !== $written ) ) {
				throw new Api_Exception( esc_html__( 'The download from earmark was incomplete.', 'earmark-store' ) );
			}
			$failed = false;
		} finally {
			fclose( $handle );
			if ( $failed ) {
				Storage::delete( $name );
			}
		}
		return $name;
	}

	/**
	 * Tests address, key and scope. Returns true or an error.
	 */
	public static function test() {
		if ( '' === Settings::key() ) {
			return new \WP_Error( 'earmark_key', __( 'Please paste your API key first.', 'earmark-store' ) );
		}
		try {
			self::call( 'GET', '/api/me/licences' );
			// A key that may only read is refused here with 403; a full key finds no such job.
			self::call( 'DELETE', '/api/jobs/' . wp_generate_uuid4() );
		} catch ( Api_Exception $e ) {
			if ( 404 !== $e->getCode() ) {
				return new \WP_Error( 'earmark_api', $e->getMessage() );
			}
		}
		return true;
	}

	/**
	 * The plan does not allow something: HTTP 402, or a job that reached the limit while it waited.
	 *
	 * @param string $limit  works, purchase-ids or ''.
	 * @param string $detail Message from earmark.
	 */
	public static function plan_error( $limit, $detail ) {
		if ( 'purchase-ids' === $limit ) {
			$message = __( 'Your earmark plan does not include purchase IDs.', 'earmark-store' );
		} elseif ( 'works' === $limit ) {
			$message = __( 'All marked tracks of your earmark plan are used.', 'earmark-store' );
		} else {
			/* translators: %s: error message from the service */
			$message = sprintf( __( 'Your earmark plan does not allow this: %s', 'earmark-store' ), $detail );
		}
		$error        = new Api_Exception( esc_html( $message ), 402, true );
		$error->limit = $limit;
		return $error;
	}

	/**
	 * Sends one request.
	 *
	 * @param string        $path      Path.
	 * @param array         $args      Arguments for wp_remote_request.
	 * @param bool          $auth      Send the API key.
	 * @param callable|null $configure Changes the cURL handle (streaming).
	 * @throws Api_Exception On any failure.
	 */
	private static function send( $path, array $args, $auth, $configure = null ) {
		$url = Settings::api_url() . $path;
		if ( 0 !== strpos( $url, 'https://' ) && ! ( defined( 'EARMARK_STORE_ALLOW_HTTP' ) && EARMARK_STORE_ALLOW_HTTP ) ) {
			throw new Api_Exception( esc_html__( 'The earmark address must start with https://.', 'earmark-store' ), 0, true );
		}
		if ( ! function_exists( 'curl_init' ) ) {
			throw new Api_Exception( esc_html__( 'The PHP extension cURL is missing. Your web host can switch it on.', 'earmark-store' ), 0, true );
		}
		$args['redirection'] = 0;
		$args['user-agent']  = 'earmark-store/' . EARMARK_STORE_VERSION; // The default would send this shop's address.
		$args['headers']     = isset( $args['headers'] ) ? $args['headers'] : array();
		if ( $auth ) {
			$args['headers']['Authorization'] = 'Bearer ' . Settings::key();
		}
		if ( $configure ) {
			$hook = static function ( $curl, $request, $request_url ) use ( $configure, $url ) {
				if ( $request_url === $url ) {
					$configure( $curl );
				}
			};
			add_action( 'http_api_curl', $hook, 99, 3 );
		}
		$response = wp_remote_request( $url, $args );
		if ( $configure ) {
			remove_action( 'http_api_curl', $hook, 99 );
		}
		if ( is_wp_error( $response ) ) {
			/* translators: %s: technical error */
			throw new Api_Exception( esc_html( sprintf( __( 'earmark could not be reached (%s).', 'earmark-store' ), $response->get_error_message() ) ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			return $response;
		}
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		$detail = is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ? sanitize_text_field( $data['error'] ) : "HTTP $status";
		if ( 401 === $status ) {
			$message = __( 'earmark does not accept the API key. Create a new one on the earmark website and paste it on the setup page.', 'earmark-store' );
		} elseif ( 403 === $status ) {
			$message = __( 'This API key may only read. Create a key for a store on the earmark website.', 'earmark-store' );
		} elseif ( 402 === $status ) {
			throw self::plan_error( isset( $data['limit'] ) && is_string( $data['limit'] ) ? $data['limit'] : '', $detail ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped there.
		} elseif ( 503 === $status || 429 === $status ) {
			$message = __( 'earmark is busy at the moment.', 'earmark-store' );
		} elseif ( 413 === $status ) {
			$message = __( 'The file is too large for earmark. Save it as FLAC, which is about half the size of WAV at the same quality, or split it, and upload it again.', 'earmark-store' );
		} else {
			/* translators: %s: error message from the service */
			$message = sprintf( __( 'earmark reported a problem: %s', 'earmark-store' ), $detail );
		}
		throw new Api_Exception( esc_html( $message ), (int) $status, $status < 500 && ! in_array( $status, array( 408, 425, 429 ), true ) );
	}
}
