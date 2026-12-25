<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\RateQuote;

/**
 * The order amount that price rules look at: all goods in the order after discounts, without
 * delivery and fees, with tax when the shop shows cart prices with tax.
 */
final class OrderGoodsAmount {

	/** Null when there is no cart. */
	public static function in_cart(): ?string {
		$cart = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->cart ?? null ) : null;

		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return null;
		}

		$total = 0.0;

		foreach ( $cart->get_cart() as $item ) {
			$total += is_array( $item ) ? self::line( $item['line_total'] ?? 0, $item['line_tax'] ?? 0 ) : 0;
		}

		return self::rounded( $total );
	}

	/** The cart as it will be once this product is in it. Null when the product has no price. */
	public static function in_cart_with( int $product_id, int $variation_id, int $quantity ): ?string {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $variation_id > 0 ? $variation_id : $product_id ) : null;

		if ( ! is_object( $product ) || ! function_exists( 'wc_get_price_including_tax' ) || ! is_numeric( $product->get_price() ) ) {
			return null;
		}

		$args  = [ 'qty' => max( 1, $quantity ) ];
		$price = self::with_tax() ? wc_get_price_including_tax( $product, $args ) : wc_get_price_excluding_tax( $product, $args );

		return self::rounded( (float) ( self::in_cart() ?? 0 ) + (float) $price );
	}

	public static function in_order( \WC_Order $order ): string {
		$total = 0.0;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$total += self::line( $item->get_total( 'edit' ), self::with_tax() ? $item->get_total_tax( 'edit' ) : 0 );
		}

		return self::rounded( $total );
	}

	private static function line( mixed $total, mixed $tax ): float {
		return (float) $total + ( self::with_tax() ? (float) $tax : 0.0 );
	}

	private static function with_tax(): bool {
		return function_exists( 'get_option' ) && 'incl' === get_option( 'woocommerce_tax_display_cart' );
	}

	/** Rounded as the shop prints prices: the customer is judged by the amount they can see. */
	private static function rounded( float $amount ): string {
		return number_format( $amount, function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2, '.', '' );
	}
}
