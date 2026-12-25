<?php
/** Prints what the shop saved for one order, for the browser order tests: `wp eval-file read-order.php <id>`. */

$order = wc_get_order( (int) $args[0] );
if ( ! $order instanceof WC_Order ) {
	WP_CLI::error( 'There is no such order.' );
}
echo wp_json_encode(
	[
		'guest'    => 0 === $order->get_customer_id(),
		'payment'  => $order->get_payment_method(),
		'note'     => $order->get_customer_note(),
		'total'    => (float) $order->get_total(),
		'delivery' => (float) $order->get_shipping_total(),
		'method'   => $order->get_shipping_method(),
		'products' => array_values( array_map( static fn( $item ): string => $item->get_name(), $order->get_items() ) ),
		'billing'  => $order->get_billing_address_1(),
		'shipping' => $order->get_shipping_address_1(),
	]
);
