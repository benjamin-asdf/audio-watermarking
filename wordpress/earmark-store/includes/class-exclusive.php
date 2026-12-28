<?php
/**
 * Exclusive licences: sellable once.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * One row per product decides who gets the exclusive licence. All changes are single SQL statements
 * guarded by the primary key or by the previous state, so concurrent orders cannot both win.
 *
 * Checkout reserves; payment decides. A reservation ends when its order is cancelled, failed or
 * still unpaid after an hour (orders on hold, e.g. bank transfer, keep it until they are cancelled).
 */
class Exclusive {
	const HOLD_SECONDS = 3600;

	/**
	 * The row of a product, or null.
	 *
	 * @param int $product_id Product.
	 */
	public static function get( $product_id ) {
		return DB::row( 'exclusive', 'product_id', $product_id );
	}

	/**
	 * Whether the exclusive licence has been sold.
	 *
	 * @param int $product_id Product.
	 * @param int $except     Do not count a sale in this order.
	 */
	public static function is_sold( $product_id, $except = 0 ) {
		$row = self::get( $product_id );
		return $row && 'sold' === $row['state'] && (int) $row['order_id'] !== (int) $except;
	}

	/**
	 * Reserves the exclusive licence for an order. False if somebody else holds it.
	 *
	 * @param int $product_id Product.
	 * @param int $order_id   Order.
	 */
	public static function reserve( $product_id, $order_id ) {
		global $wpdb;
		if ( self::insert( $product_id, $order_id, 'reserved' ) ) {
			return true;
		}
		$row = self::get( $product_id );
		if ( ! $row ) {
			return self::insert( $product_id, $order_id, 'reserved' );
		}
		if ( (int) $row['order_id'] === (int) $order_id ) {
			return true;
		}
		if ( 'sold' === $row['state'] || ! self::is_stale( $row ) ) {
			return false;
		}
		return 1 === $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET order_id = %d, created_at = %d WHERE product_id = %d AND order_id = %d AND state = 'reserved'",
				DB::table( 'exclusive' ),
				$order_id,
				time(),
				$product_id,
				$row['order_id']
			)
		);
	}

	/**
	 * Called when an order with the exclusive licence is paid. The first paid order wins, even if its
	 * own reservation had expired and somebody else reserved in the meantime.
	 *
	 * @param int $product_id Product.
	 * @param int $order_id   Order.
	 */
	public static function settle( $product_id, $order_id ) {
		global $wpdb;
		if ( self::insert( $product_id, $order_id, 'sold' ) ) {
			return true;
		}
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET order_id = %d, state = 'sold' WHERE product_id = %d AND state = 'reserved'",
				DB::table( 'exclusive' ),
				$order_id,
				$product_id
			)
		);
		$row = self::get( $product_id );
		return 1 === $changed || ( $row && (int) $row['order_id'] === (int) $order_id );
	}

	/**
	 * Gives the exclusive licence back (refund, or a checkout that did not go through).
	 *
	 * @param int $product_id Product.
	 * @param int $order_id   Order that holds it.
	 */
	public static function release( $product_id, $order_id ) {
		global $wpdb;
		$wpdb->delete(
			DB::table( 'exclusive' ),
			array(
				'product_id' => $product_id,
				'order_id'   => $order_id,
			)
		);
	}

	/**
	 * Inserts the row; false if there is one already.
	 *
	 * @param int    $product_id Product.
	 * @param int    $order_id   Order.
	 * @param string $state      reserved or sold.
	 */
	private static function insert( $product_id, $order_id, $state ) {
		global $wpdb;
		return 1 === $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (product_id, order_id, state, created_at) VALUES (%d, %d, %s, %d)',
				DB::table( 'exclusive' ),
				$product_id,
				$order_id,
				$state,
				time()
			)
		);
	}

	/**
	 * Whether a reservation no longer counts.
	 *
	 * @param array $row Row.
	 */
	private static function is_stale( array $row ) {
		$order = wc_get_order( $row['order_id'] );
		if ( ! $order || $order->has_status( array( 'cancelled', 'failed', 'refunded', 'trash' ) ) ) {
			return true;
		}
		return $order->has_status( array( 'pending', 'checkout-draft' ) ) && $row['created_at'] < time() - self::HOLD_SECONDS;
	}
}
