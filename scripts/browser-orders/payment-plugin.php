<?php
/**
 * Stands in for a payment plugin in the browser order tests. Payment plugins such as Paystack and
 * Stripe listen to WooCommerce's payment hook for every order, whichever method the customer picks.
 * It listens only while a test sets the option. setup.sh copies it to the throwaway shop.
 */

declare(strict_types=1);

if ( 'yes' === get_option( 'browser_orders_payment_plugin' ) ) {
	add_action(
		'woocommerce_rest_checkout_process_payment_with_context',
		static function ( $context, &$result ): void {
			update_option( 'browser_orders_payment_plugin', 'heard ' . $context->payment_method );
		},
		8,
		2
	);
}
