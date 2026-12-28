<?php
/**
 * Plugin Name:          Earmark Store
 * Plugin URI:           https://benjamin-schwerdtner.de/earmark/
 * Description:          Sell your music with a licence. Upload a track, choose licences and prices; every file is marked with an inaudible earmark ID.
 * Version:              0.2.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.5
 * WC tested up to:      11.4
 * Author:               Benjamin Schwerdtner
 * Author URI:           https://benjamin-schwerdtner.de/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          earmark-store
 * Domain Path:          /languages
 *
 * @package Earmark_Store
 */

defined( 'ABSPATH' ) || exit;

define( 'EARMARK_STORE_VERSION', '0.2.0' );
define( 'EARMARK_STORE_FILE', __FILE__ );
define( 'EARMARK_STORE_PATH', plugin_dir_path( __FILE__ ) );

foreach ( array( 'db', 'settings', 'modules', 'storage', 'api', 'plan', 'licences', 'exclusive', 'track', 'marking', 'sales', 'downloads', 'looks', 'player', 'catalogue', 'albums', 'tags', 'analysis', 'admin', 'track-editor', 'plugin' ) as $earmark_store_part ) {
	require_once EARMARK_STORE_PATH . 'includes/class-' . $earmark_store_part . '.php';
}
unset( $earmark_store_part );

register_activation_hook( __FILE__, array( 'Earmark_Store\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Earmark_Store\\Plugin', 'deactivate' ) );
Earmark_Store\Plugin::start();
