<?php
/**
 * Sales: what each paid order line gets.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * One row per order line with a licence.
 *
 * Status: preparing (background work), ready, failed (producer has to act), revoked (refunded),
 * cancelled (the order was cancelled or its payment failed after the sale), conflict (paid after the
 * track had been sold exclusively; to be refunded).
 *
 * A refund is final. A cancelled sale is made anew if its order is paid again: with a new purchase ID,
 * or as a conflict if the track has been sold exclusively in the meantime.
 */
class Sales {
	const PAID = '_earmark_paid'; // Order meta: somebody has confirmed the payment, see is_settled().
	const TOLD = '_earmark_told'; // Order meta: the producer knows that the order waits.

	/**
	 * Orders whose payment was reported or confirmed during this request, id => true.
	 *
	 * @var array
	 */
	private static $confirmed = array();

	/**
	 * Hooks into WooCommerce. Orders are only accessed through WooCommerce's order API (HPOS).
	 */
	public static function hooks() {
		// The order remembers the exact licence version from the moment it is placed.
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'remember_licence' ), 10, 3 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hide_meta' ) );

		// Checkout: exclusive licences are reserved before any payment starts.
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'claim_classic' ), 5, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'claim' ), 5 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'claim_order_pay' ) );

		// Paid. Priority 5: before WooCommerce sends its mails, so that they contain the links.
		add_action( 'woocommerce_pre_payment_complete', array( __CLASS__, 'on_confirmation' ) );
		add_action( 'woocommerce_order_edit_status', array( __CLASS__, 'on_confirmation' ), 10, 2 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_paid_status' ), 5, 2 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_paid_status' ), 5, 2 );
		add_action( 'woocommerce_order_status_on-hold_to_processing', array( __CLASS__, 'on_release' ), 5, 2 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_paid_status' ), 5 );
		add_action( 'woocommerce_payment_complete_order_status_processing', array( __CLASS__, 'on_paid_status' ) ); // Cash on delivery, reported later.
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 10, 4 ); // After all of the above.

		// The money is gone again.
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_cancel' ), 10, 2 );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'on_cancel' ), 10, 2 );

		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refund' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'on_refund' ) );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'on_delete_order' ) );
		add_action( 'earmark_store_revoke', array( __CLASS__, 'revoke_remote' ) );

		add_action( 'woocommerce_order_details_before_order_table', array( __CLASS__, 'show_in_order' ) );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'show_in_email' ), 5, 3 );
		add_filter( 'woocommerce_customer_get_downloadable_products', array( __CLASS__, 'account_downloads' ) );
		add_action( 'woocommerce_after_order_itemmeta', array( __CLASS__, 'show_in_admin' ), 10, 2 );
		add_action( 'admin_post_earmark_retry_sale', array( __CLASS__, 'handle_retry' ) );
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'add_emails' ) );
	}

	/**
	 * Stores the licence on the order line.
	 *
	 * @param \WC_Order_Item_Product $item          Order line.
	 * @param string                 $cart_item_key Unused.
	 * @param array                  $values        Cart line.
	 */
	public static function remember_licence( $item, $cart_item_key, $values ) {
		$licence = Track::licence_of( isset( $values['data'] ) ? $values['data'] : $item->get_product() );
		if ( $licence ) {
			$item->update_meta_data( '_earmark_licence', $licence );
		}
	}

	/**
	 * Hides the raw data on the order screen.
	 *
	 * @param string[] $keys Keys.
	 */
	public static function hide_meta( $keys ) {
		$keys[] = '_earmark_licence';
		return $keys;
	}

	/**
	 * A gateway is about to report a payment, or somebody sets a status by hand.
	 *
	 * @param int    $order_id Order.
	 * @param string $status   Status set by hand.
	 */
	public static function on_confirmation( $order_id, $status = 'processing' ) {
		if ( in_array( $status, wc_get_is_paid_statuses(), true ) ) {
			self::$confirmed[ $order_id ] = true;
		} else {
			unset( self::$confirmed[ $order_id ] );
		}
	}

	/**
	 * Whether money has arrived: a gateway reported the payment, somebody moved the order from "on hold"
	 * to "processing" or set the status by hand (all kept in PAID), or the order is completed or free.
	 *
	 * "Processing" alone says nothing: cash on delivery sets it at the checkout. WooCommerce's date of
	 * payment does not help, because it is set for any order that reaches this status.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function is_settled( $order ) {
		return $order->is_paid() && ( $order->get_meta( self::PAID ) || $order->has_status( 'completed' ) || (float) $order->get_total() <= 0 );
	}

	/**
	 * Whether a placed order still waits for its money.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function is_unpaid( $order ) {
		return ! self::is_settled( $order ) && ( $order->has_status( 'on-hold' ) || $order->is_paid() );
	}

	/**
	 * The order has a status that stands for "paid": delivers if money has arrived.
	 *
	 * @param int            $order_id Order.
	 * @param \WC_Order|null $order    The same, as the mails get it.
	 */
	public static function on_paid_status( $order_id, $order = null ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $order && isset( self::$confirmed[ $order_id ] ) && self::lines( $order ) ) {
			$order->update_meta_data( self::PAID, 1 );
			$order->save_meta_data();
		}
		unset( self::$confirmed[ $order_id ] );
		self::fulfil( $order_id );
	}

	/**
	 * From "on hold" to "processing": whoever did this has seen the money.
	 *
	 * @param int       $order_id Order.
	 * @param \WC_Order $order    The same.
	 */
	public static function on_release( $order_id, $order ) {
		self::on_confirmation( $order_id );
		self::on_paid_status( $order_id, $order );
	}

	/**
	 * Tells the producer, once per order, that it waits for them although WooCommerce calls it paid.
	 *
	 * @param int       $order_id Order.
	 * @param string    $from     Old status.
	 * @param string    $to       New status.
	 * @param \WC_Order $order    Order.
	 */
	public static function on_status_changed( $order_id, $from, $to, $order ) {
		if ( ! $order->is_paid() || self::is_settled( $order ) || $order->get_meta( self::TOLD ) || ! self::waiting_names( $order ) ) {
			return;
		}
		$order->update_meta_data( self::TOLD, 1 );
		$order->save_meta_data();
		$order->add_order_note( 'Earmark: ' . self::waiting_text() );
		self::mail_producer(
			array(
				'order_id' => $order_id,
				'what'     => implode( ', ', self::waiting_names( $order ) ),
				'state'    => self::waiting_text(),
			)
		);
	}

	/**
	 * What the producer has to do with an order that waits.
	 */
	private static function waiting_text() {
		return __( 'Waiting for payment, nothing has been delivered. Set the order to “Completed” when you have the money. The buyer then gets the download.', 'earmark-store' );
	}

	/**
	 * Order lines with a licence: item id => array( item, licence, product id ).
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function lines( $order ) {
		$lines = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$licence = $item->get_meta( '_earmark_licence' );
			if ( ! is_array( $licence ) ) { // Orders made by hand in the admin area.
				$licence = Track::licence_of( $item->get_product() );
			}
			if ( $licence ) {
				$lines[ $item_id ] = array( $item, $licence, $item->get_product_id() );
			}
		}
		return $lines;
	}

	/**
	 * Classic checkout.
	 *
	 * @param int       $order_id Order.
	 * @param array     $posted   Unused.
	 * @param \WC_Order $order    Order.
	 */
	public static function claim_classic( $order_id, $posted, $order ) {
		self::claim( $order );
	}

	/**
	 * Refuses an order for a track that is gone, and reserves exclusive licences.
	 *
	 * @param \WC_Order $order Order.
	 * @throws \Exception Shown to the buyer by WooCommerce; no payment is started.
	 */
	public static function claim( $order ) {
		$reserved = array();
		foreach ( self::lines( $order ) as list( $item, $licence, $product_id ) ) {
			$message = '';
			if ( Exclusive::is_sold( $product_id, $order->get_id() ) ) {
				/* translators: %s: track */
				$message = sprintf( __( '“%s” has just been sold exclusively and is no longer available. Please remove it from your cart.', 'earmark-store' ), $item->get_name() );
			} elseif ( $licence['fields']['exclusive'] ) {
				if ( Exclusive::reserve( $product_id, $order->get_id() ) ) {
					$reserved[] = $product_id;
				} else {
					/* translators: %s: track */
					$message = sprintf( __( 'Someone else is buying the exclusive licence for “%s” right now. Please choose another licence or try again later.', 'earmark-store' ), $item->get_name() );
				}
			}
			if ( $message ) {
				foreach ( $reserved as $id ) {
					Exclusive::release( $id, $order->get_id() );
				}
				if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) && defined( 'REST_REQUEST' ) ) {
					throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'earmark_not_available', esc_html( $message ), 409 );
				}
				throw new \Exception( esc_html( $message ) );
			}
		}
	}

	/**
	 * "Pay for order" page: same check, reported as a notice, which stops the payment.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function claim_order_pay( $order ) {
		try {
			self::claim( $order );
		} catch ( \Exception $e ) {
			wc_add_notice( $e->getMessage(), 'error' );
		}
	}

	/**
	 * Creates the sales of a paid order. Runs on several hooks; the unique order line makes it happen once.
	 *
	 * @param int $order_id Order.
	 */
	public static function fulfil( $order_id ) {
		global $wpdb;
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::is_settled( $order ) ) {
			return;
		}
		foreach ( self::lines( $order ) as $item_id => list( $item, $licence, $product_id ) ) {
			$old = DB::row( 'sales', 'item_id', $item_id );
			if ( ( $old && 'cancelled' !== $old['status'] ) || self::is_refunded( $order, $item ) ) {
				continue;
			}
			$track     = Track::get( $product_id );
			$exclusive = $licence['fields']['exclusive'];
			$allowed   = $exclusive ? Exclusive::settle( $product_id, $order->get_id() ) : ! Exclusive::is_sold( $product_id, $order->get_id() );
			$personal  = $track && Track::is_personal( $track ) && (float) $item->get_subtotal() > 0; // Free ones cost a robot nothing.
			$row       = array(
				'order_id'   => $order->get_id(),
				'item_id'    => $item_id,
				'product_id' => $product_id,
				'status'     => $allowed ? 'preparing' : 'conflict',
				'personal'   => (int) $personal,
				'title'      => mb_substr( Track::title( $product_id ), 0, 300 ),
				'artist'     => mb_substr( $track ? Track::artist( $track ) : '', 0, 200 ),
				'licence'    => wp_json_encode( $licence ),
				'token'      => bin2hex( random_bytes( 20 ) ),
				'buyer_id'   => $personal ? bin2hex( random_bytes( 16 ) ) : '',
				'created_at' => time(),
				'updated_at' => time(),
			);
			$document  = 'licences/' . $licence['sha256'] . '.php';
			if ( Storage::exists( $document ) ) {
				$row['document'] = $document;
				if ( $allowed && ! $personal && $track && 'ready' === $track['status'] ) {
					$row = array_merge( $row, self::shared_file( $track ) );
				}
			}
			if ( $old ) {
				$row     = self::renewed( $old, $row );
				$sale_id = (int) $old['id'];
				if ( 1 !== DB::update( 'sales', $row, array( 'id' => $sale_id, 'status' => 'cancelled', 'revoke_state' => $old['revoke_state'] ) ) ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
					continue;
				}
			} else {
				$sale_id = self::insert( $row );
				if ( ! $sale_id ) {
					continue;
				}
			}
			if ( ! $allowed ) {
				/* translators: %s: track */
				$order->add_order_note( sprintf( __( 'Earmark: “%s” had already been sold exclusively when this payment arrived. Nothing was delivered. Please refund this item.', 'earmark-store' ), $row['title'] ) );
				self::mail_producer( self::problem( DB::row( 'sales', 'id', $sale_id ) ) );
				continue;
			}
			if ( $exclusive ) {
				Track::retire( $product_id );
				Marking::schedule_hook( 'earmark_store_record', $product_id );
				/* translators: %s: track */
				$order->add_order_note( sprintf( __( 'Earmark: exclusive licence for “%s” sold. The track has left the store.', 'earmark-store' ), $row['title'] ) );
			}
			if ( 'preparing' === $row['status'] ) {
				Sale_Marking::schedule( $sale_id );
			}
		}
	}

	/**
	 * Stores a new sale. Returns its id, or 0 if the order line has one already.
	 *
	 * @param array $row Columns.
	 */
	private static function insert( array $row ) {
		global $wpdb;
		$columns = implode( ', ', array_keys( $row ) );
		$marks   = implode( ', ', array_fill( 0, count( $row ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- fixed column names, one %s per value.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i ($columns, error) VALUES ($marks, '')", array_merge( array( DB::table( 'sales' ) ), array_values( $row ) ) ) );
		return 1 === $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Columns that make a cancelled sale anew. The links stay the same, so that those in old mails work
	 * again. While the old purchase ID is still to be revoked, the sale keeps it and waits; the track
	 * is taken from now on. See revoke_remote().
	 *
	 * @param array $old Sale as it was.
	 * @param array $row Columns of a new one.
	 */
	private static function renewed( array $old, array $row ) {
		$row += array_fill_keys( array( 'document', 'work_id', 'purchase_id', 'revoke_state', 'master', 'file', 'file_format', 'job_id', 'error' ), '' );
		if ( 'pending' === $old['revoke_state'] ) {
			$row = array_merge( $row, array_intersect_key( $old, array_flip( array( 'work_id', 'purchase_id', 'buyer_id', 'job_id', 'revoke_state' ) ) ) );
			if ( 'ready' === $row['status'] ) { // Has the shared file by now; fetched after the wait.
				$row['status'] = 'preparing';
				$row['file']   = '';
			}
		}
		unset( $row['token'], $row['created_at'] );
		$row['attempts'] = 0;
		return $row;
	}

	/**
	 * Columns for a sale that gets the track's marked file.
	 *
	 * @param array $track Track.
	 */
	public static function shared_file( array $track ) {
		return array(
			'status'      => 'ready',
			'work_id'     => $track['work_id'],
			'file'        => $track['marked'],
			'file_format' => $track['marked_format'],
		);
	}

	/**
	 * Sales of an order, by order line.
	 *
	 * @param int $order_id Order.
	 */
	public static function of_order( $order_id ) {
		global $wpdb;
		$sales = array();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id', DB::table( 'sales' ), $order_id ), ARRAY_A );
		foreach ( $rows as $row ) {
			$sales[ $row['item_id'] ] = $row;
		}
		return $sales;
	}

	/**
	 * Refund: revokes every line that has been refunded in full.
	 *
	 * @param int $order_id Order.
	 */
	public static function on_refund( $order_id ) {
		$order = wc_get_order( $order_id );
		$sales = $order ? self::of_order( $order_id ) : array();
		foreach ( $sales as $item_id => $sale ) {
			$item = $order->get_item( $item_id );
			if ( 'revoked' === $sale['status'] || ( ! $order->has_status( 'refunded' ) && ( ! $item || ! self::is_refunded( $order, $item ) ) ) ) {
				continue;
			}
			if ( 'cancelled' === $sale['status'] ) { // Everything has been closed already.
				DB::update( 'sales', array( 'status' => 'revoked' ), array( 'id' => $sale['id'] ) );
			} else {
				self::revoke( $sale, $order );
			}
		}
	}

	/**
	 * Order cancelled or failed after the sale (chargeback, payment confirmed by mistake): ends its sales
	 * like a refund. An earlier confirmation of the payment no longer counts.
	 *
	 * @param int            $order_id Order.
	 * @param \WC_Order|null $order    The same.
	 */
	public static function on_cancel( $order_id, $order = null ) {
		$sales = self::of_order( $order_id );
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$order->delete_meta_data( self::PAID );
		$order->save_meta_data();
		foreach ( $sales as $sale ) {
			if ( ! in_array( $sale['status'], array( 'revoked', 'cancelled' ), true ) ) {
				self::revoke( $sale, $order, 'cancelled' );
			}
		}
	}

	/**
	 * Whether an order line has been given back: its quantity, or its whole price.
	 *
	 * @param \WC_Order              $order Order.
	 * @param \WC_Order_Item_Product $item  Order line.
	 */
	private static function is_refunded( $order, $item ) {
		if ( abs( $order->get_qty_refunded_for_item( $item->get_id() ) ) >= $item->get_quantity() ) {
			return true;
		}
		$total = (float) $item->get_total();
		return $total > 0 && (float) $order->get_total_refunded_for_item( $item->get_id() ) >= $total - 0.001;
	}

	/**
	 * Ends a sale: no more downloads, own copy deleted, purchase ID revoked in the background.
	 *
	 * @param array     $sale   Sale.
	 * @param \WC_Order $order  Order.
	 * @param string    $status Why: revoked (refund) or cancelled.
	 */
	private static function revoke( array $sale, $order, $status = 'revoked' ) {
		$conflict = 'conflict' === $sale['status'];
		$remote   = 'pending' === $sale['revoke_state'] || ( $sale['personal'] && ! $conflict );
		DB::update(
			'sales',
			array(
				'status'       => $status,
				'error'        => '',
				'revoke_state' => $remote ? 'pending' : '',
			),
			array( 'id' => $sale['id'] )
		);
		Storage::release( $sale['file'] );
		Storage::release( $sale['master'] );
		if ( $remote ) {
			Marking::schedule_hook( 'earmark_store_revoke', $sale['id'] );
		}
		$licence = json_decode( $sale['licence'], true );
		if ( $licence['fields']['exclusive'] && ! $conflict ) {
			Exclusive::release( $sale['product_id'], $sale['order_id'] );
			Track::withdraw( $sale['product_id'] );
			/* translators: %s: track */
			$order->add_order_note( sprintf( __( 'Earmark: the exclusive sale of “%s” has ended. The track is still private; publish it again if you want to sell it.', 'earmark-store' ), $sale['title'] ) );
		}
		if ( 'cancelled' === $status ) {
			/* translators: %s: track */
			$note = __( 'Earmark: this order was cancelled or its payment failed. Licence and download for “%s” have ended.', 'earmark-store' );
		} else {
			/* translators: %s: track */
			$note = __( 'Earmark: licence and download for “%s” revoked.', 'earmark-store' );
		}
		$order->add_order_note( sprintf( $note, $sale['title'] ) );
	}

	/**
	 * Background: revokes the purchase ID at earmark.
	 *
	 * @param int $sale_id Sale.
	 */
	public static function revoke_remote( $sale_id ) {
		if ( ! DB::lock( 'sales', 'id', $sale_id ) ) {
			if ( DB::row( 'sales', 'id', $sale_id ) ) { // Marking still runs; it may be creating the purchase.
				Marking::schedule_hook( 'earmark_store_revoke', $sale_id, 60 );
			}
			return;
		}
		$sale  = DB::row( 'sales', 'id', $sale_id );
		$again = false;
		try {
			if ( 'pending' === $sale['revoke_state'] ) {
				$again = self::end_purchase( $sale );
			}
		} catch ( Api_Exception $e ) {
			$attempts = (int) $sale['attempts'];
			DB::update(
				'sales',
				array(
					'attempts' => $attempts + 1,
					'error'    => html_entity_decode( $e->getMessage(), ENT_QUOTES, 'UTF-8' ),
				),
				array( 'id' => $sale_id )
			);
			Marking::schedule_hook( 'earmark_store_revoke', $sale_id, Marking::RETRY_AFTER[ min( $attempts, count( Marking::RETRY_AFTER ) - 1 ) ] );
		} finally {
			DB::unlock( 'sales', 'id', $sale_id );
		}
		if ( $again ) {
			Sale_Marking::schedule( $sale_id );
		} elseif ( 'cancelled' === $sale['status'] ) {
			self::fulfil( $sale['order_id'] ); // Paid again at the very moment this changed the sale.
		}
	}

	/**
	 * Revokes the purchase of a sale. If earmark refuses for good, the producer is told and the sale goes
	 * on all the same. Returns whether the buyer has paid again and now gets a new copy.
	 *
	 * @param array $sale Sale.
	 * @throws Api_Exception If it is worth another try.
	 */
	private static function end_purchase( array $sale ) {
		$purchase_id = $sale['purchase_id'];
		try {
			$purchase_id = $purchase_id ? $purchase_id : self::find_purchase( $sale );
			if ( $purchase_id ) {
				Api::call( 'POST', "/api/purchases/$purchase_id/revoke" );
			}
		} catch ( Api_Exception $e ) {
			// A wrong or read-only key can be corrected, and the refunded licence must not stay valid until then.
			if ( ! $e->permanent || in_array( $e->getCode(), array( 401, 403 ), true ) ) {
				throw $e;
			}
			$order = wc_get_order( $sale['order_id'] );
			if ( $order ) {
				/* translators: 1: purchase ID or buyer ID, 2: track, 3: reason */
				$order->add_order_note( sprintf( __( 'Earmark: the ID %1$s in the buyer’s old copy of “%2$s” could not be revoked: %3$s It is not tried again. The download is closed, but earmark still shows the old licence as valid.', 'earmark-store' ), $purchase_id ? $purchase_id : $sale['buyer_id'], $sale['title'], html_entity_decode( $e->getMessage(), ENT_QUOTES, 'UTF-8' ) ) );
			}
		}
		if ( $sale['job_id'] ) {
			Marking::delete_job( $sale['job_id'] );
		}
		$done = array(
			'revoke_state' => 'done',
			'job_id'       => '',
			'purchase_id'  => $purchase_id,
			'error'        => '',
			'attempts'     => 0,
		);
		do { // The order may be paid again or refunded meanwhile.
			$now = DB::row( 'sales', 'id', $sale['id'] );
			if ( ! $now ) {
				return false;
			}
			$again = 'preparing' === $now['status'];
			$new   = array(
				'work_id'     => '',
				'purchase_id' => '',
				'buyer_id'    => $now['personal'] ? bin2hex( random_bytes( 16 ) ) : '',
			);
		} while ( 1 !== DB::update( 'sales', ( $again ? $new : array() ) + $done, array( 'id' => $sale['id'], 'status' => $now['status'] ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		return $again;
	}

	/**
	 * Finds a purchase whose creation was never confirmed to us.
	 *
	 * @param array $sale Sale.
	 */
	private static function find_purchase( array $sale ) {
		if ( ! $sale['work_id'] ) {
			return '';
		}
		$found = Api::call( 'GET', '/api/me/purchases?work-id=' . rawurlencode( $sale['work_id'] ) );
		foreach ( isset( $found['purchases'] ) && is_array( $found['purchases'] ) ? $found['purchases'] : array() as $purchase ) {
			if ( isset( $purchase['buyer-id'], $purchase['id'] ) && $purchase['buyer-id'] === $sale['buyer_id'] && ctype_digit( (string) $purchase['id'] ) ) {
				return (string) $purchase['id'];
			}
		}
		return '';
	}

	/**
	 * Order deleted for good: the buyer's own copy goes with it. The licence itself stays valid.
	 *
	 * @param int $order_id Order.
	 */
	public static function on_delete_order( $order_id ) {
		global $wpdb;
		foreach ( self::of_order( $order_id ) as $sale ) {
			$wpdb->delete( DB::table( 'sales' ), array( 'id' => $sale['id'] ) );
			Storage::release( $sale['file'] );
			Storage::release( $sale['master'] );
		}
	}

	/**
	 * After background work: mail to the buyer once everything in the order is there, or to the producer.
	 *
	 * @param array $sale Sale.
	 */
	public static function on_finished( array $sale ) {
		$order = wc_get_order( $sale['order_id'] );
		if ( ! $order ) {
			return;
		}
		if ( 'failed' === $sale['status'] ) {
			/* translators: 1: track, 2: error */
			$order->add_order_note( sprintf( __( 'Earmark: the file for “%1$s” could not be prepared: %2$s Use “Try again” at the item.', 'earmark-store' ), $sale['title'], $sale['error'] ) );
			self::mail_producer( self::problem( $sale ) );
		} elseif ( 'ready' === $sale['status'] ) {
			$open = wp_list_filter( self::of_order( $sale['order_id'] ), array( 'status' => 'preparing' ) );
			if ( ! $open ) {
				$mails = WC()->mailer()->get_emails();
				$mails['Earmark_Download_Ready']->trigger( $order );
			}
		}
	}

	/**
	 * A sale as mail_producer() takes it.
	 *
	 * @param array $sale Sale.
	 */
	private static function problem( array $sale ) {
		return array(
			'order_id' => $sale['order_id'],
			'what'     => $sale['artist'] . ' – ' . $sale['title'],
			'state'    => self::admin_state( $sale ),
		);
	}

	/**
	 * Tells the producer that a sale needs attention.
	 *
	 * @param array $problem order_id, what (tracks), state (in words).
	 */
	private static function mail_producer( array $problem ) {
		$mails = WC()->mailer()->get_emails();
		$mails['Earmark_Sale_Problem']->trigger( $problem );
	}

	/**
	 * Registers the two mails (sent by this shop, editable under WooCommerce > Settings > Emails).
	 *
	 * @param array $emails Mails.
	 */
	public static function add_emails( $emails ) {
		require_once EARMARK_STORE_PATH . 'includes/emails.php';
		$emails['Earmark_Download_Ready'] = new Email_Download_Ready();
		$emails['Earmark_Sale_Problem']   = new Email_Sale_Problem();
		return $emails;
	}

	/**
	 * Whether the buyer may download now.
	 *
	 * @param array           $sale  Sale.
	 * @param \WC_Order|false $order Order.
	 */
	public static function is_open( array $sale, $order ) {
		return 'ready' === $sale['status'] && $order && self::is_settled( $order );
	}

	/**
	 * Whether the file is still to come, by itself or after the producer has acted.
	 *
	 * @param array $sale Sale.
	 */
	public static function is_waiting( array $sale ) {
		return in_array( $sale['status'], array( 'preparing', 'failed' ), true );
	}

	/**
	 * Explains the state to the buyer.
	 *
	 * @param array     $sale  Sale.
	 * @param \WC_Order $order Order.
	 */
	private static function buyer_message( array $sale, $order ) {
		switch ( $sale['status'] ) {
			case 'ready':
				return self::is_settled( $order ) ? '' : __( 'Downloads are paused because this order is not paid.', 'earmark-store' );
			case 'preparing':
				return (int) $sale['attempts'] > 1 // One is counted while an upload runs.
					? __( 'Your copy takes longer than usual. It is tried again automatically. You will get an email when it is ready.', 'earmark-store' )
					: __( 'Your personal copy is being prepared. This usually takes a few minutes. You will get an email when it is ready.', 'earmark-store' );
			case 'failed':
				return __( 'Your copy is delayed. The seller has been told and will take care of it. You will get an email when it is ready.', 'earmark-store' );
			case 'conflict':
				return __( 'This track was sold exclusively to someone else before your payment arrived. The seller will refund you.', 'earmark-store' );
			case 'cancelled':
				return self::is_unpaid( $order ) ? self::unpaid_message() : __( 'This order was cancelled or its payment failed. The licence is not valid.', 'earmark-store' );
			default:
				return __( 'This purchase was refunded. The licence is no longer valid.', 'earmark-store' );
		}
	}

	/**
	 * Tells the buyer that the seller waits for the money.
	 */
	private static function unpaid_message() {
		return __( 'Your download appears here as soon as the seller has confirmed your payment.', 'earmark-store' );
	}

	/**
	 * Tracks in an order that waits for its money, as they are called in the order.
	 *
	 * @param \WC_Order $order Order.
	 * @return string[]
	 */
	private static function waiting_names( $order ) {
		$names = array();
		foreach ( self::is_unpaid( $order ) ? array_diff_key( self::lines( $order ), self::of_order( $order->get_id() ) ) : array() as list( $item ) ) {
			$names[] = html_entity_decode( wp_strip_all_tags( $item->get_name() ), ENT_QUOTES, 'UTF-8' );
		}
		return $names;
	}

	/**
	 * What the buyer sees for one sale; also returned by the status route.
	 *
	 * @param array     $sale  Sale.
	 * @param \WC_Order $order Order.
	 */
	public static function buyer_html( array $sale, $order ) {
		$message = self::buyer_message( $sale, $order );
		if ( $message ) {
			return '<p class="earmark-state" role="status">' . esc_html( $message ) . '</p>';
		}
		$licence = json_decode( $sale['licence'], true );
		$html    = '<p class="earmark-links"><a class="button wp-element-button" href="' . esc_url( Downloads::url( $sale, 'audio' ) ) . '">'
			/* translators: %s: file format, e.g. WAV */
			. esc_html( sprintf( __( 'Download track (%s)', 'earmark-store' ), strtoupper( $sale['file_format'] ) ) ) . '</a> '
			. '<a href="' . esc_url( Downloads::url( $sale, 'licence' ) ) . '">' . esc_html__( 'Download licence', 'earmark-store' ) . '</a></p>';
		$credit  = Licences::credit( $licence, $sale['artist'], $sale['title'] );
		if ( $credit ) {
			$html .= '<p class="earmark-credit">' . esc_html__( 'Please credit it like this:', 'earmark-store' ) . ' <strong>' . esc_html( $credit ) . '</strong></p>';
		}
		return $html;
	}

	/**
	 * The "Your music" section.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $live  Let the page check for progress.
	 */
	private static function section_html( $order, $live ) {
		$html = '';
		foreach ( self::of_order( $order->get_id() ) as $sale ) {
			$licence = json_decode( $sale['licence'], true );
			/* translators: 1: licence name, 2: version number */
			$label   = sprintf( __( 'Licence: %1$s (version %2$d)', 'earmark-store' ), $licence['name'], $licence['version'] );
			$poll    = $live && self::is_waiting( $sale )
				? ' data-earmark-status="' . esc_url( add_query_arg( 'key', $sale['token'], rest_url( 'earmark-store/v1/sales/' . $sale['id'] ) ) ) . '"' : '';
			$html   .= '<li><strong>' . esc_html( $sale['artist'] . ' – ' . $sale['title'] ) . '</strong><br><span class="earmark-licence-name">'
				. esc_html( $label ) . '</span>'
				. '<div class="earmark-sale"' . $poll . '>' . self::buyer_html( $sale, $order ) . '</div></li>';
		}
		foreach ( self::waiting_names( $order ) as $name ) {
			$html .= '<li><strong>' . esc_html( $name ) . '</strong><div class="earmark-sale"><p class="earmark-state" role="status">' . esc_html( self::unpaid_message() ) . '</p></div></li>';
		}
		return $html ? '<section class="earmark-order"><h2>' . esc_html__( 'Your music', 'earmark-store' ) . '</h2><ul>' . $html . '</ul></section>' : '';
	}

	/**
	 * On the thank-you page and in the customer account.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function show_in_order( $order ) {
		$html = $order instanceof \WC_Order ? self::section_html( $order, true ) : '';
		if ( $html ) {
			wp_enqueue_style( 'earmark-store' );
			wp_enqueue_script( 'earmark-store-order' );
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in section_html().
		}
	}

	/**
	 * In mails to the buyer.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Mail to the shop.
	 * @param bool      $plain_text    Text mail.
	 */
	public static function show_in_email( $order, $sent_to_admin, $plain_text = false ) {
		if ( $sent_to_admin || ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! $plain_text ) {
			echo self::section_html( $order, false ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in section_html().
			return;
		}
		echo self::section_text( $order ); // phpcs:ignore WordPress.Security.EscapeOutput -- text mail.
	}

	/**
	 * The section as plain text.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function section_text( $order ) {
		$text = '';
		foreach ( self::of_order( $order->get_id() ) as $sale ) {
			$message = self::buyer_message( $sale, $order );
			$text   .= $sale['artist'] . ' – ' . $sale['title'] . "\n";
			$text   .= $message ? $message . "\n\n" : __( 'Track:', 'earmark-store' ) . ' ' . esc_url_raw( Downloads::url( $sale, 'audio' ) ) . "\n"
				. __( 'Licence:', 'earmark-store' ) . ' ' . esc_url_raw( Downloads::url( $sale, 'licence' ) ) . "\n\n";
		}
		foreach ( self::waiting_names( $order ) as $name ) {
			$text .= $name . "\n" . self::unpaid_message() . "\n\n";
		}
		return $text ? __( 'Your music', 'earmark-store' ) . "\n\n" . $text : '';
	}

	/**
	 * Adds tracks and licences to "My account > Downloads".
	 *
	 * @param array $downloads Downloads.
	 */
	public static function account_downloads( $downloads ) {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return $downloads;
		}
		$orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'status'      => wc_get_is_paid_statuses(),
				'limit'       => 200,
			)
		);
		foreach ( $orders as $order ) {
			foreach ( self::of_order( $order->get_id() ) as $sale ) {
				if ( ! self::is_open( $sale, $order ) ) {
					continue;
				}
				foreach ( array( 'audio' => __( 'Track', 'earmark-store' ), 'licence' => __( 'Licence', 'earmark-store' ) ) as $what => $label ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
					$url         = Downloads::url( $sale, $what );
					$downloads[] = array(
						'download_url'        => $url,
						'download_id'         => 'earmark-' . $sale['id'] . '-' . $what,
						'product_id'          => (int) $sale['product_id'],
						'product_name'        => $sale['artist'] . ' – ' . $sale['title'],
						'product_url'         => '',
						'download_name'       => $label,
						'order_id'            => $order->get_id(),
						'order_key'           => $order->get_order_key(),
						'downloads_remaining' => '',
						'access_expires'      => null,
						'file'                => array(
							'name' => $label,
							'file' => $url,
						),
					);
				}
			}
		}
		return $downloads;
	}

	/**
	 * State in words for the producer.
	 *
	 * @param array $sale Sale.
	 */
	public static function admin_state( array $sale ) {
		$states = array(
			'preparing' => __( 'The buyer’s file is being prepared', 'earmark-store' ),
			'ready'     => __( 'Delivered', 'earmark-store' ),
			'failed'    => __( 'Not delivered: needs your attention', 'earmark-store' ),
			'conflict'  => __( 'Not delivered: the track had already been sold exclusively. Please refund this item', 'earmark-store' ),
			'revoked'   => __( 'Refunded: licence and download revoked', 'earmark-store' ),
			'cancelled' => __( 'Order cancelled or payment failed: licence and download have ended', 'earmark-store' ),
		);
		$state  = $states[ $sale['status'] ];
		if ( 'pending' === $sale['revoke_state'] && in_array( $sale['status'], array( 'revoked', 'cancelled' ), true ) ) {
			$state = __( 'Download closed, the purchase ID is being revoked', 'earmark-store' );
		}
		return $state . ( $sale['error'] ? '. ' . $sale['error'] : '' );
	}

	/**
	 * At the order line in the admin area.
	 *
	 * @param int            $item_id Order line.
	 * @param \WC_Order_Item $item    Order line.
	 */
	public static function show_in_admin( $item_id, $item ) {
		$sale = $item instanceof \WC_Order_Item_Product ? DB::row( 'sales', 'item_id', $item_id ) : null;
		if ( ! $sale ) {
			$order = $item instanceof \WC_Order_Item_Product ? $item->get_order() : null;
			if ( $order && self::is_unpaid( $order ) && isset( self::lines( $order )[ $item_id ] ) ) {
				echo '<div class="earmark-admin-sale"><p><strong>Earmark:</strong> ' . esc_html( self::waiting_text() ) . '</p></div>';
			}
			return;
		}
		$licence = json_decode( $sale['licence'], true );
		$problem = in_array( $sale['status'], array( 'failed', 'conflict' ), true );
		echo '<div class="earmark-admin-sale"><p' . ( $problem ? ' class="earmark-problem"' : '' ) . '><strong>Earmark:</strong> ' . esc_html( self::admin_state( $sale ) ) . '</p><p class="description">';
		/* translators: 1: licence name, 2: version number */
		echo esc_html( sprintf( __( 'Licence %1$s, version %2$d', 'earmark-store' ), $licence['name'], $licence['version'] ) );
		if ( $sale['personal'] ) {
			echo '<br>' . esc_html__( 'Buyer ID sent to earmark:', 'earmark-store' ) . ' <code>' . esc_html( $sale['buyer_id'] ) . '</code>';
			if ( $sale['purchase_id'] ) {
				echo '<br>' . esc_html__( 'Purchase ID in the buyer’s file:', 'earmark-store' ) . ' <code>' . esc_html( $sale['purchase_id'] ) . '</code>';
			}
		} elseif ( $sale['work_id'] ) {
			echo '<br>' . esc_html__( 'Track ID in the file:', 'earmark-store' ) . ' <code>' . esc_html( $sale['work_id'] ) . '</code>';
		}
		echo '</p>';
		if ( in_array( $sale['status'], array( 'failed', 'preparing' ), true ) || 'pending' === $sale['revoke_state'] ) {
			echo '<p><a class="button" href="' . esc_url( self::retry_url( $sale ) ) . '">' . esc_html__( 'Try again now', 'earmark-store' ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * Link that repeats the background work.
	 *
	 * @param array $sale Sale.
	 */
	public static function retry_url( array $sale ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=earmark_retry_sale&sale=' . $sale['id'] ), 'earmark_retry_sale_' . $sale['id'] );
	}

	/**
	 * Handles that link.
	 */
	public static function handle_retry() {
		$sale_id = isset( $_GET['sale'] ) ? absint( $_GET['sale'] ) : 0;
		check_admin_referer( 'earmark_retry_sale_' . $sale_id );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'earmark-store' ), '', array( 'response' => 403 ) );
		}
		$sale = DB::row( 'sales', 'id', $sale_id );
		if ( $sale && 'pending' === $sale['revoke_state'] ) {
			Marking::schedule_hook( 'earmark_store_revoke', $sale_id );
		} elseif ( $sale && in_array( $sale['status'], array( 'failed', 'preparing' ), true ) ) {
			Sale_Marking::start( $sale_id );
		}
		$order = $sale ? wc_get_order( $sale['order_id'] ) : false;
		wp_safe_redirect( $order ? $order->get_edit_order_url() : admin_url( 'admin.php?page=earmark-store' ) );
		exit;
	}

	/**
	 * Sales that need the producer.
	 */
	public static function problems() {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status IN ('failed', 'conflict') ORDER BY id DESC LIMIT 50", DB::table( 'sales' ) ), ARRAY_A );
	}
}
