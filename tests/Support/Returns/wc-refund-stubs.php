<?php

declare(strict_types=1);

if ( ! function_exists( 'wc_create_refund' ) ) {
	/** @param array<string, mixed> $args */
	function wc_create_refund( array $args = [] ): mixed {
		$GLOBALS['cetech_de_test_refunds'][] = $args;

		return $GLOBALS['cetech_de_test_refund_answer'] ?? new WC_Order_Refund( [ 'id' => 900, 'amount' => $args['amount'] ] );
	}
}

if ( ! function_exists( 'wc_get_payment_gateway_by_order' ) ) {
	function wc_get_payment_gateway_by_order( mixed $order ): mixed {
		return '' === $order->get_payment_method() ? false : new WC_Payment_Gateway( $order->get_payment_method() );
	}
}

if ( ! function_exists( 'wc_get_price_decimals' ) ) {
	function wc_get_price_decimals(): int {
		return 2;
	}
}
