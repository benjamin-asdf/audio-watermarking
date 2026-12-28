<?php
/**
 * Settings and the API key.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's options.
 */
class Settings {
	const OPTION     = 'earmark_store_settings';
	const KEY_OPTION = 'earmark_store_key';

	/**
	 * All settings with defaults.
	 */
	public static function all() {
		return wp_parse_args(
			get_option( self::OPTION, array() ),
			array(
				'artist'           => '',
				'contact'          => '',
				'format'           => 'wav',
				'personal'         => true, // For all tracks; counts only while the module "Purchase IDs" is on.
				'licences'         => array(), // Licence id => price for new tracks.
				'delete_on_remove' => false,
				'modules'          => array(), // Ids of modules that are on.
				'look'             => 'catalogue',
				'look_custom'      => array(), // Look id => changed values.
				'music_page'       => 0,
				'ai_auto'          => true, // Ask for suggestions as soon as a new track is marked.
			)
		);
	}

	/**
	 * One setting.
	 *
	 * @param string $name Name.
	 */
	public static function get( $name ) {
		return self::all()[ $name ];
	}

	/**
	 * Saves some settings, keeps the others.
	 *
	 * @param array $values Already sanitized values.
	 */
	public static function save( array $values ) {
		update_option( self::OPTION, array_merge( self::all(), $values ), true );
	}

	/**
	 * Whether wp-config.php sets the key.
	 */
	public static function key_is_constant() {
		return defined( 'EARMARK_STORE_API_KEY' ) && '' !== EARMARK_STORE_API_KEY;
	}

	/**
	 * The API key or ''.
	 */
	public static function key() {
		if ( self::key_is_constant() ) {
			return (string) EARMARK_STORE_API_KEY;
		}
		$saved = get_option( self::KEY_OPTION );
		return is_array( $saved ) && isset( $saved['key'] ) ? (string) $saved['key'] : '';
	}

	/**
	 * Saves the key. It is wrapped in an array because wp-admin/options.php shows plain strings.
	 *
	 * @param string $key New key, '' removes it.
	 */
	public static function save_key( $key ) {
		if ( '' === $key ) {
			delete_option( self::KEY_OPTION );
		} else {
			update_option( self::KEY_OPTION, array( 'key' => $key ), false );
		}
	}

	/**
	 * The last characters of the key, enough to recognise it.
	 */
	public static function key_hint() {
		$key = self::key();
		return strlen( $key ) >= 16 ? substr( $key, -4 ) : '';
	}

	/**
	 * Base URL of the earmark service, without trailing slash.
	 */
	public static function api_url() {
		$url = defined( 'EARMARK_STORE_API_URL' ) ? EARMARK_STORE_API_URL : 'https://benjamin-schwerdtner.de/earmark';
		return untrailingslashit( $url );
	}
}
