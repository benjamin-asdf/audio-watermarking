<?php
/**
 * Test shop only: a payment method that succeeds at once, for the classic and the block checkout.
 */
add_filter(
	'woocommerce_payment_gateways',
	static function ( $gateways ) {
		if ( ! class_exists( 'Earmark_Dev_Gateway' ) ) {
			class Earmark_Dev_Gateway extends WC_Payment_Gateway {
				public function __construct() {
					$this->id           = 'earmark_test';
					$this->title        = 'Test payment';
					$this->method_title = 'Test payment';
					$this->has_fields   = false;
					$this->supports     = array( 'products', 'refunds' );
					$this->enabled      = 'yes';
				}
				public function process_payment( $order_id ) {
					$order = wc_get_order( $order_id );
					$order->payment_complete( 'test-' . $order_id );
					WC()->cart->empty_cart();
					return array(
						'result'   => 'success',
						'redirect' => $this->get_return_url( $order ),
					);
				}
				public function process_refund( $order_id, $amount = null, $reason = '' ) {
					return true;
				}
			}
		}
		$gateways[] = 'Earmark_Dev_Gateway';
		return $gateways;
	}
);

add_action(
	'woocommerce_blocks_payment_method_type_registration',
	static function ( $registry ) {
		$registry->register(
			new class() extends Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
				protected $name = 'earmark_test';
				public function initialize() {}
				public function is_active() {
					return true;
				}
				public function get_payment_method_script_handles() {
					wp_register_script( 'earmark-dev-pay', false, array( 'wc-blocks-registry', 'wp-element' ), '1', true );
					wp_add_inline_script(
						'earmark-dev-pay',
						"(function(){var e=wp.element.createElement('span',null,'Test payment');wc.wcBlocksRegistry.registerPaymentMethod({name:'earmark_test',label:e,content:e,edit:e,ariaLabel:'Test payment',canMakePayment:function(){return true;},supports:{features:['products']}});})();"
					);
					return array( 'earmark-dev-pay' );
				}
			}
		);
	}
);
