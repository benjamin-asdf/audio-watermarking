<?php
/**
 * Shop basics for the test environment: currency, guest checkout, and three payment methods
 * ("Test payment" from the mu-plugin pays at once, bank transfer and cash on delivery stay unpaid).
 */
update_option( 'woocommerce_currency', 'EUR' );
update_option( 'woocommerce_default_country', 'DE:DE-NI' );
update_option( 'woocommerce_enable_guest_checkout', 'yes' );
update_option( 'woocommerce_coming_soon', 'no' );
update_option( 'woocommerce_onboarding_profile', array( 'skipped' => true ) );
update_option( 'woocommerce_task_list_hidden', 'yes' );
update_option(
	'woocommerce_bacs_settings',
	array(
		'enabled' => 'yes',
		'title'   => 'Bank transfer',
	)
);
update_option(
	'woocommerce_cod_settings',
	array(
		'enabled' => 'yes',
		'title'   => 'Cash on delivery',
	)
);
WC_Install::create_pages();
echo "Shop configured\n";
