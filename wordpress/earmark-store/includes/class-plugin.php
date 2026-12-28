<?php
/**
 * Start, activation, daily chores.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Wires everything together.
 */
class Plugin {
	/**
	 * Called when the plugin file is loaded.
	 */
	public static function start() {
		add_action( 'plugins_loaded', array( __CLASS__, 'load' ) );
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
	}

	/**
	 * Registers all hooks if WooCommerce is there.
	 */
	public static function load() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'woocommerce_missing' ) );
			return;
		}
		DB::install();
		Track::hooks();
		Marking::hooks();
		Sales::hooks();
		Downloads::hooks();
		Player::hooks();
		Catalogue::hooks();
		Looks::hooks();
		Plan::hooks();
		Modules::hooks();
		Track_Editor::hooks();
		if ( is_admin() ) {
			Admin::hooks();
		}
		add_action( 'earmark_store_daily', array( __CLASS__, 'daily' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Works with WooCommerce's order tables and the block checkout.
	 */
	public static function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', EARMARK_STORE_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', EARMARK_STORE_FILE, true );
		}
	}

	/**
	 * Notice for WordPress versions without "Requires Plugins".
	 */
	public static function woocommerce_missing() {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Earmark Store needs WooCommerce. Please install and activate it.', 'earmark-store' ) . '</p></div>';
	}

	/**
	 * Makes sure the two recurring jobs exist.
	 */
	public static function schedule() {
		if ( get_option( 'earmark_store_resend_records' ) ) { // Set by an update of the plugin.
			delete_option( 'earmark_store_resend_records' );
			as_enqueue_async_action( 'earmark_store_check_records', array( 0 ), Marking::GROUP );
		}
		if ( get_transient( 'earmark_store_scheduled' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( 'earmark_store_watch', array(), Marking::GROUP ) ) {
			as_schedule_recurring_action( time() + 900, 900, 'earmark_store_watch', array(), Marking::GROUP );
		}
		if ( ! as_has_scheduled_action( 'earmark_store_daily', array(), Marking::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, 'earmark_store_daily', array(), Marking::GROUP );
		}
		set_transient( 'earmark_store_scheduled', 1, 12 * HOUR_IN_SECONDS );
	}

	/**
	 * Daily: new licence versions, abandoned uploads, tracks waiting for the plan, outdated public records.
	 */
	public static function daily() {
		Storage::clean_tmp();
		Licences::all( true );
		Plan::resume();
		Track::check_records();
	}

	/**
	 * Activation.
	 */
	public static function activate() {
		DB::install();
		update_option( 'earmark_store_flush', 1 );
	}

	/**
	 * Deactivation: stops the background work; it is resumed after activation.
	 */
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Marking::GROUP );
		}
		delete_transient( 'earmark_store_scheduled' );
	}
}
