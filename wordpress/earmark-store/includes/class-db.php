<?php
/**
 * The plugin's three tables.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Tables: tracks (one row per product), sales (one row per order item), exclusive (one row per track
 * whose exclusive licence is reserved or sold; the primary key makes it sellable once).
 */
class DB {
	const VERSION = '1';

	const LOCK_SECONDS = 1800;

	/**
	 * Full name of a table.
	 *
	 * @param string $name tracks, sales or exclusive.
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'earmark_' . $name;
	}

	/**
	 * Creates or updates the tables when the schema version changed.
	 */
	public static function install() {
		if ( get_option( 'earmark_store_db_version' ) === self::VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate   = $wpdb->get_charset_collate();
		$tracks    = self::table( 'tracks' );
		$sales     = self::table( 'sales' );
		$exclusive = self::table( 'exclusive' );
		dbDelta(
			"CREATE TABLE $tracks (
  product_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'new',
  work_id varchar(20) NOT NULL DEFAULT '',
  artist varchar(200) NOT NULL DEFAULT '',
  isrc varchar(12) NOT NULL DEFAULT '',
  personal varchar(3) NOT NULL DEFAULT '',
  master varchar(100) NOT NULL DEFAULT '',
  master_name varchar(200) NOT NULL DEFAULT '',
  marked varchar(100) NOT NULL DEFAULT '',
  marked_format varchar(4) NOT NULL DEFAULT '',
  preview varchar(100) NOT NULL DEFAULT '',
  duration double NOT NULL DEFAULT 0,
  peaks longtext NOT NULL,
  record_sha256 char(64) NOT NULL DEFAULT '',
  job_id varchar(64) NOT NULL DEFAULT '',
  attempts int(10) unsigned NOT NULL DEFAULT 0,
  error text NOT NULL,
  locked_until bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (product_id),
  KEY status (status)
) $collate;"
		);
		dbDelta(
			"CREATE TABLE $sales (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  item_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'preparing',
  personal tinyint(1) NOT NULL DEFAULT 0,
  title varchar(300) NOT NULL DEFAULT '',
  artist varchar(200) NOT NULL DEFAULT '',
  licence longtext NOT NULL,
  document varchar(100) NOT NULL DEFAULT '',
  token varchar(64) NOT NULL,
  work_id varchar(20) NOT NULL DEFAULT '',
  buyer_id varchar(64) NOT NULL DEFAULT '',
  purchase_id varchar(20) NOT NULL DEFAULT '',
  revoke_state varchar(10) NOT NULL DEFAULT '',
  master varchar(100) NOT NULL DEFAULT '',
  file varchar(100) NOT NULL DEFAULT '',
  file_format varchar(4) NOT NULL DEFAULT '',
  job_id varchar(64) NOT NULL DEFAULT '',
  attempts int(10) unsigned NOT NULL DEFAULT 0,
  error text NOT NULL,
  locked_until bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY item_id (item_id),
  KEY order_id (order_id),
  KEY product_id (product_id),
  KEY status (status)
) $collate;"
		);
		dbDelta(
			"CREATE TABLE $exclusive (
  product_id bigint(20) unsigned NOT NULL,
  order_id bigint(20) unsigned NOT NULL,
  state varchar(10) NOT NULL,
  created_at bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (product_id)
) $collate;"
		);
		update_option( 'earmark_store_db_version', self::VERSION );
	}

	/**
	 * One row as an array, or null.
	 *
	 * @param string     $table Table.
	 * @param string     $key   Key column.
	 * @param int|string $id    Key value.
	 */
	public static function row( $table, $key, $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %s', self::table( $table ), $key, $id ), ARRAY_A );
	}

	/**
	 * Updates rows and their timestamp; returns the number of rows that matched and changed.
	 *
	 * @param string $table Table.
	 * @param array  $data  Column values.
	 * @param array  $where Conditions (equality).
	 */
	public static function update( $table, array $data, array $where ) {
		global $wpdb;
		$data['updated_at'] = time();
		return (int) $wpdb->update( self::table( $table ), $data, $where );
	}

	/**
	 * Takes the work lock of a row, so that two background runs never process it at once.
	 *
	 * @param string     $table Table.
	 * @param string     $key   Key column.
	 * @param int|string $id    Key value.
	 */
	public static function lock( $table, $key, $id ) {
		global $wpdb;
		return 1 === $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET locked_until = %d WHERE %i = %d AND locked_until < %d',
				self::table( $table ),
				time() + self::LOCK_SECONDS,
				$key,
				$id,
				time()
			)
		);
	}

	/**
	 * Releases the work lock.
	 *
	 * @param string     $table Table.
	 * @param string     $key   Key column.
	 * @param int|string $id    Key value.
	 */
	public static function unlock( $table, $key, $id ) {
		global $wpdb;
		$wpdb->update( self::table( $table ), array( 'locked_until' => 0 ), array( $key => $id ) );
	}
}
