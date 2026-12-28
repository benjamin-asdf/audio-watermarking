<?php
/**
 * Private files: masters, marked files, licence documents.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps audio where a web server cannot hand it out, without relying on .htaccess (nginx ignores it):
 *
 * 1. The folder lies next to the WordPress folder, outside the web root, when that is writable.
 *    Otherwise it is a folder with a random name in uploads.
 * 2. Every file is a PHP file whose first line ends the script and stops the parser; the audio
 *    follows it. Requested directly, it answers 403 and nothing else.
 * 3. A folder inside the web root is tested by requesting a probe file; as long as that test has
 *    not passed, no audio is accepted.
 *
 * Files are named by a relative name such as "masters/0f3a….php".
 */
class Storage {
	const GUARD   = '<?php http_response_code( 403 ); exit; __halt_compiler();';
	const FOLDERS = array( 'masters', 'files', 'licences', 'tmp' );
	const OPTION  = 'earmark_store_folder';
	const PREVIEW = 'earmark-previews';

	/**
	 * Absolute path of the private folder without trailing slash; created on first use.
	 *
	 * @return string|\WP_Error
	 */
	public static function folder() {
		static $ready = null;
		$path         = defined( 'EARMARK_STORE_DIR' ) ? untrailingslashit( EARMARK_STORE_DIR ) : get_option( self::OPTION );
		if ( ! $path ) {
			$path = self::choose_folder();
			update_option( self::OPTION, $path, false );
		}
		if ( $ready === $path ) {
			return $path;
		}
		foreach ( self::FOLDERS as $folder ) {
			if ( ! wp_mkdir_p( "$path/$folder" ) ) {
				/* translators: %s: folder path */
				return new \WP_Error( 'earmark_folder', sprintf( __( 'The folder %s cannot be created or written to.', 'earmark-store' ), $path ) );
			}
		}
		self::write_if_missing( "$path/index.php", self::GUARD );
		self::write_if_missing( "$path/.htaccess", "Require all denied\n" );
		$ready = $path;
		return $path;
	}

	/**
	 * Picks the folder: outside the web root if possible, else a random name in uploads.
	 */
	private static function choose_folder() {
		$name    = 'earmark-store-' . bin2hex( random_bytes( 12 ) );
		$parent  = dirname( untrailingslashit( ABSPATH ) );
		$webroot = isset( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) ) : false;
		if ( $webroot && ! self::is_inside( $parent, $webroot ) && '/' !== $parent && wp_is_writable( $parent ) ) {
			return "$parent/$name";
		}
		return untrailingslashit( wp_upload_dir( null, false )['basedir'] ) . "/$name";
	}

	/**
	 * Whether $path is $parent or lies below it.
	 *
	 * @param string $path   Path.
	 * @param string $parent Possible parent.
	 */
	private static function is_inside( $path, $parent ) {
		$path   = trailingslashit( wp_normalize_path( realpath( $path ) ? realpath( $path ) : $path ) );
		$parent = trailingslashit( wp_normalize_path( realpath( $parent ) ? realpath( $parent ) : $parent ) );
		return 0 === strpos( $path, $parent );
	}

	/**
	 * URL under which the web server would serve the folder, '' if it lies outside the web root.
	 *
	 * @param string $path Folder.
	 */
	private static function url_of( $path ) {
		$uploads = wp_upload_dir( null, false );
		$roots   = array(
			$uploads['basedir'] => $uploads['baseurl'],
			WP_CONTENT_DIR      => content_url(),
			ABSPATH             => site_url(),
		);
		foreach ( $roots as $root => $url ) {
			if ( self::is_inside( $path, $root ) ) {
				$real = wp_normalize_path( realpath( $path ) ? realpath( $path ) : $path );
				$base = wp_normalize_path( realpath( $root ) ? realpath( $root ) : $root );
				return untrailingslashit( $url ) . '/' . ltrim( substr( $real, strlen( untrailingslashit( $base ) ) ), '/' );
			}
		}
		return '';
	}

	/**
	 * Checks that private files are really private. Returns true or an error to show the producer.
	 *
	 * @param bool $again Repeat the test even if it passed before.
	 * @return true|\WP_Error
	 */
	public static function check( $again = false ) {
		$path = self::folder();
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$url = self::url_of( $path );
		if ( '' === $url ) {
			return true;
		}
		if ( ! $again && get_option( 'earmark_store_folder_ok' ) === $path ) {
			return true;
		}
		delete_option( 'earmark_store_folder_ok' );
		$marker = 'earmark-probe-' . bin2hex( random_bytes( 8 ) );
		$name   = 'tmp/' . bin2hex( random_bytes( 16 ) ) . '.php';
		if ( false === file_put_contents( "$path/$name", self::GUARD . $marker ) ) {
			return new \WP_Error( 'earmark_folder', __( 'The private folder cannot be written to.', 'earmark-store' ) );
		}
		$response = wp_remote_get(
			"$url/$name",
			array(
				'timeout'   => 15,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core filter.
			)
		);
		self::delete( $name );
		$hint = __( 'Ask your web host for a folder outside the public web folder and set it in wp-config.php: define( \'EARMARK_STORE_DIR\', \'/path/to/folder\' );', 'earmark-store' );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'earmark_probe',
				/* translators: %s: error message */
				sprintf( __( 'Could not check whether your private files are protected, because this site cannot reach itself (%s).', 'earmark-store' ), $response->get_error_message() ) . ' ' . $hint
			);
		}
		if ( false !== strpos( wp_remote_retrieve_body( $response ), $marker ) ) {
			return new \WP_Error( 'earmark_public', __( 'Your web server would hand out private files to anyone. Nothing has been stored.', 'earmark-store' ) . ' ' . $hint );
		}
		update_option( 'earmark_store_folder_ok', $path, false );
		return true;
	}

	/**
	 * A new relative name.
	 *
	 * @param string $folder One of FOLDERS.
	 */
	public static function new_name( $folder ) {
		return $folder . '/' . bin2hex( random_bytes( 16 ) ) . '.php';
	}

	/**
	 * Absolute path for a relative name, '' for anything that is not one of ours.
	 *
	 * @param string $name Relative name.
	 */
	public static function path( $name ) {
		$folder = self::folder();
		return ! is_wp_error( $folder ) && preg_match( '#^(masters|files|licences|tmp)/[0-9a-f]{32,64}\.php$#D', $name )
			? "$folder/$name" : '';
	}

	/**
	 * Whether the file exists.
	 *
	 * @param string $name Relative name.
	 */
	public static function exists( $name ) {
		$path = self::path( $name );
		return '' !== $path && is_file( $path );
	}

	/**
	 * Creates a file and returns a handle positioned for writing its content.
	 *
	 * @param string $name Relative name.
	 * @return resource|false
	 */
	public static function create( $name ) {
		$path   = self::path( $name );
		$handle = $path ? fopen( $path, 'wb' ) : false;
		if ( $handle ) {
			fwrite( $handle, self::GUARD );
		}
		return $handle;
	}

	/**
	 * Opens a file, positioned at the start of its content.
	 *
	 * @param string $name Relative name.
	 * @param string $mode Mode for fopen: rb, or ab to append.
	 * @return resource|false
	 */
	public static function open( $name, $mode = 'rb' ) {
		$handle = self::exists( $name ) ? fopen( self::path( $name ), $mode ) : false;
		if ( $handle && 'rb' === $mode ) {
			fseek( $handle, strlen( self::GUARD ) );
		}
		return $handle;
	}

	/**
	 * Size of the content in bytes.
	 *
	 * @param string $name Relative name.
	 */
	public static function size( $name ) {
		$path = self::path( $name );
		clearstatcache( true, $path );
		return is_file( $path ) ? max( 0, filesize( $path ) - strlen( self::GUARD ) ) : 0;
	}

	/**
	 * Whether the disk has room for so many bytes and some reserve; true if the host does not tell.
	 *
	 * @param int $bytes Bytes.
	 */
	public static function has_room( $bytes ) {
		$folder = self::folder();
		$free   = function_exists( 'disk_free_space' ) && ! is_wp_error( $folder ) ? @disk_free_space( $folder ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- disabled on some hosts.
		return false === $free || null === $free || $free >= $bytes + 50 * MB_IN_BYTES;
	}

	/**
	 * Moves a file to another folder and returns its new name, '' on failure.
	 *
	 * @param string $name   Relative name.
	 * @param string $folder Target folder.
	 */
	public static function move( $name, $folder ) {
		$to = self::new_name( $folder );
		return self::exists( $name ) && rename( self::path( $name ), self::path( $to ) ) ? $to : '';
	}

	/**
	 * Deletes a file.
	 *
	 * @param string $name Relative name.
	 */
	public static function delete( $name ) {
		if ( self::exists( $name ) ) {
			wp_delete_file( self::path( $name ) );
		}
	}

	/**
	 * Deletes a master or audio file unless a track or a sale still uses it.
	 *
	 * @param string $name Relative name.
	 */
	public static function release( $name ) {
		global $wpdb;
		if ( '' === $name ) {
			return;
		}
		$tracks = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE master = %s OR marked = %s', DB::table( 'tracks' ), $name, $name ) );
		$sales  = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE (file = %s AND status NOT IN ('revoked', 'cancelled')) OR (master = %s AND status IN ('preparing', 'failed'))",
				DB::table( 'sales' ),
				$name,
				$name
			)
		);
		if ( 0 === $tracks + $sales ) {
			self::delete( $name );
		}
	}

	/**
	 * Recognises audio by its first bytes, not by its name. Returns wav, flac, aiff, mp3 or ''.
	 *
	 * @param string $head First 16 bytes.
	 */
	public static function audio_type( $head ) {
		$first = substr( $head, 0, 4 );
		$form  = substr( $head, 8, 4 );
		if ( ( 'RIFF' === $first || 'RF64' === $first ) && 'WAVE' === $form ) {
			return 'wav';
		}
		if ( 'fLaC' === $first ) {
			return 'flac';
		}
		if ( 'FORM' === $first && ( 'AIFF' === $form || 'AIFC' === $form ) ) {
			return 'aiff';
		}
		if ( 'ID3' === substr( $head, 0, 3 ) || ( strlen( $head ) > 1 && 0xFF === ord( $head[0] ) && 0xE2 === ( ord( $head[1] ) & 0xE6 ) ) ) {
			return 'mp3';
		}
		return '';
	}

	/**
	 * Audio type of a stored file.
	 *
	 * @param string $name Relative name.
	 */
	public static function type_of( $name ) {
		$handle = self::open( $name );
		if ( ! $handle ) {
			return '';
		}
		$head = (string) fread( $handle, 16 );
		fclose( $handle );
		return self::audio_type( $head );
	}

	/**
	 * Copies a marked preview into the public uploads folder; the only audio that is ever public.
	 *
	 * @param string $name Relative name of the downloaded preview.
	 * @return string Public file name or ''.
	 */
	public static function publish_preview( $name ) {
		$dir = wp_upload_dir( null, false )['basedir'] . '/' . self::PREVIEW;
		$in  = self::open( $name );
		if ( ! $in || ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		$size = self::size( $name );
		$file = bin2hex( random_bytes( 12 ) ) . '.mp3';
		$out  = fopen( "$dir/$file", 'wb' );
		$ok   = $out && 0 < $size && stream_copy_to_stream( $in, $out ) === $size;
		fclose( $in );
		if ( $out ) {
			$ok = fclose( $out ) && $ok;
		}
		clearstatcache( true, "$dir/$file" );
		if ( $ok && filesize( "$dir/$file" ) === $size ) {
			return $file;
		}
		self::delete_preview( $file ); // A full disk leaves a part of it.
		return '';
	}

	/**
	 * Public URL of a preview.
	 *
	 * @param string $file Public file name.
	 */
	public static function preview_url( $file ) {
		return set_url_scheme( wp_upload_dir( null, false )['baseurl'] ) . '/' . self::PREVIEW . '/' . $file;
	}

	/**
	 * Deletes a public preview.
	 *
	 * @param string $file Public file name.
	 */
	public static function delete_preview( $file ) {
		if ( preg_match( '/^[0-9a-f]{24}\.mp3$/D', $file ) ) {
			wp_delete_file( wp_upload_dir( null, false )['basedir'] . '/' . self::PREVIEW . '/' . $file );
		}
	}

	/**
	 * Removes unfinished uploads older than a day.
	 */
	public static function clean_tmp() {
		$folder = self::folder();
		if ( is_wp_error( $folder ) ) {
			return;
		}
		foreach ( (array) glob( "$folder/tmp/*.php" ) as $file ) {
			if ( filemtime( $file ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Writes a small file once.
	 *
	 * @param string $path    Path.
	 * @param string $content Content.
	 */
	private static function write_if_missing( $path, $content ) {
		if ( ! file_exists( $path ) ) {
			file_put_contents( $path, $content );
		}
	}
}
