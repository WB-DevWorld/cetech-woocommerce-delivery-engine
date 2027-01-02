<?php

declare(strict_types=1);

namespace CetechManualMomo;

/**
 * The cart of an unpaid MoMo order, kept in the shopper's own session. When the order ends without
 * money, the items can go back into the cart exactly as they were, with what other plugins stored
 * on them. Another browser has another session, so there nothing is offered.
 */
final class KeptCart {

	private const SESSION = 'cetech_momo_cart';

	public static function hooks(): void {
		add_filter( 'woocommerce_should_clear_cart_after_payment', [ self::class, 'not_for_a_cancelled_order' ] );
	}

	/** Call it just before the cart is emptied. */
	public static function keep( \WC_Order $order ): void {
		WC()->session?->set(
			self::SESSION,
			[
				'order' => $order->get_id(),
				'cart'  => WC()->cart->get_cart_for_session(),
			]
		);
	}

	public static function has( \WC_Order $order ): bool {
		$kept = WC()->session?->get( self::SESSION );

		return is_array( $kept ) && $order->get_id() === ( $kept['order'] ?? 0 ) && ! empty( $kept['cart'] );
	}

	/**
	 * Works once for each order, and only when it was cancelled. A line that is in the cart again already
	 * is left as it is. WooCommerce reads the cart on the next page, and drops what can't be bought any more.
	 */
	public static function put_back( \WC_Order $order ): bool {
		if ( ! $order->has_status( 'cancelled' ) || ! self::has( $order ) ) {
			return false;
		}
		$session = WC()->session;
		$session->set( 'cart', WC()->cart->get_cart_for_session() + $session->get( self::SESSION )['cart'] );
		$session->set( 'cart_totals', null );
		$session->set( self::SESSION, null );

		return true;
	}

	/** WooCommerce empties the cart whenever "Order received" is opened, also for an order that was cancelled. */
	public static function not_for_a_cancelled_order( mixed $clear ): mixed {
		$order = $clear ? wc_get_order( absint( get_query_var( 'order-received' ) ) ) : null;

		return $order instanceof \WC_Order && Gateway::ID === $order->get_payment_method() && $order->has_status( 'cancelled' ) ? false : $clear;
	}
}
