<?php
/**
 * Two mails, sent by the shop itself: "your download is ready" and "a sale needs attention".
 *
 * Loaded only when WooCommerce builds its list of mails.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * To the buyer, when copies that took longer are ready.
 */
class Email_Download_Ready extends \WC_Email {
	/**
	 * Settings.
	 */
	public function __construct() {
		$this->id             = 'earmark_download_ready';
		$this->customer_email = true;
		$this->title          = __( 'Earmark: download ready', 'earmark-store' );
		$this->description    = __( 'Sent to the buyer when a personal copy has been prepared.', 'earmark-store' );
		$this->placeholders   = array( '{order_number}' => '' );
		parent::__construct();
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return __( 'Your music from {site_title} is ready', 'earmark-store' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return __( 'Your music is ready', 'earmark-store' );
	}

	/**
	 * Sends the mail.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function trigger( $order ) {
		$this->setup_locale();
		$this->object                         = $order;
		$this->recipient                      = $order->get_billing_email();
		$this->placeholders['{order_number}'] = $order->get_order_number();
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	/**
	 * HTML mail.
	 */
	public function get_content_html() {
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce hook.
		Sales::show_in_email( $this->object, false );
		do_action( 'woocommerce_email_footer', $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce hook.
		return ob_get_clean();
	}

	/**
	 * Text mail.
	 */
	public function get_content_plain() {
		return Sales::section_text( $this->object );
	}
}

/**
 * To the producer, when a sale could not be delivered.
 */
class Email_Sale_Problem extends \WC_Email {
	/**
	 * Settings.
	 */
	public function __construct() {
		$this->id          = 'earmark_sale_problem';
		$this->title       = __( 'Earmark: sale needs attention', 'earmark-store' );
		$this->description = __( 'Sent to you when a buyer’s file could not be prepared, a sale has to be refunded, or an order waits for you to confirm the payment.', 'earmark-store' );
		parent::__construct();
		$this->recipient = $this->get_option( 'recipient', get_option( 'admin_email' ) );
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return __( '[{site_title}] A sale needs your attention', 'earmark-store' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return __( 'A sale needs your attention', 'earmark-store' );
	}

	/**
	 * Sends the mail.
	 *
	 * @param array $problem order_id, what (tracks), state (in words).
	 */
	public function trigger( $problem ) {
		$this->setup_locale();
		$this->object = $problem;
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	/**
	 * The message as lines.
	 */
	private function lines() {
		$order = wc_get_order( $this->object['order_id'] );
		return array(
			/* translators: 1: order number, 2: tracks */
			sprintf( __( 'Order %1$s: %2$s', 'earmark-store' ), $order ? $order->get_order_number() : $this->object['order_id'], $this->object['what'] ),
			$this->object['state'],
			$order ? $order->get_edit_order_url() : '',
		);
	}

	/**
	 * HTML mail.
	 */
	public function get_content_html() {
		list( $what, $state, $url ) = $this->lines();
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce hook.
		echo '<p>' . esc_html( $what ) . '</p><p>' . esc_html( $state ) . '</p><p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the order', 'earmark-store' ) . '</a></p>';
		do_action( 'woocommerce_email_footer', $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce hook.
		return ob_get_clean();
	}

	/**
	 * Text mail.
	 */
	public function get_content_plain() {
		return implode( "\n\n", $this->lines() );
	}
}
