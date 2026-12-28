<?php
/**
 * Runs when the plugin is deleted. Settings and the API key always go. Audio, buyers' files and the
 * sales data that belongs to them are only deleted if the producer ticked that box on the setup page.
 *
 * @package Earmark_Store
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

( static function () {
	global $wpdb;
	$settings = get_option( 'earmark_store_settings', array() );
	$folder   = defined( 'EARMARK_STORE_DIR' ) ? untrailingslashit( EARMARK_STORE_DIR ) : get_option( 'earmark_store_folder' );

	foreach ( array( 'settings', 'key', 'licences', 'tested', 'folder_ok' ) as $name ) {
		delete_option( 'earmark_store_' . $name );
	}
	delete_transient( 'earmark_store_scheduled' );

	if ( empty( $settings['delete_on_remove'] ) ) {
		return; // The folder's location stays known, so that a new installation finds the files.
	}

	// Only files with the names this plugin gives, never a whole folder tree.
	if ( $folder && is_dir( $folder ) ) {
		foreach ( array( 'masters', 'files', 'licences', 'tmp' ) as $part ) {
			foreach ( (array) glob( "$folder/$part/*.php" ) as $file ) {
				if ( preg_match( '#/[0-9a-f]{32,64}\.php$#D', $file ) ) {
					wp_delete_file( $file );
				}
			}
			@rmdir( "$folder/$part" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- stays if not empty.
		}
		wp_delete_file( "$folder/index.php" );
		wp_delete_file( "$folder/.htaccess" );
		@rmdir( $folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- stays if not empty.
	}
	$previews = wp_upload_dir( null, false )['basedir'] . '/earmark-previews';
	foreach ( (array) glob( "$previews/*.mp3" ) as $file ) {
		wp_delete_file( $file );
	}
	@rmdir( $previews ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- stays if not empty.
	foreach ( array( 'tracks', 'sales', 'exclusive' ) as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'earmark_' . $table ) );
	}
	delete_option( 'earmark_store_folder' );
	delete_option( 'earmark_store_db_version' );
} )();
