<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Order;

use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;

/**
 * Writes the chosen area into the order's shipping address.
 *
 * WooCommerce's address has no field for a neighbourhood, and riders, staff, emails and connected
 * systems read that address. So "Osu" goes in front of its second line, unless the customer wrote
 * it there already. Only the order changes, never the customer's saved address.
 */
final class OrderAreaLine {

	public function register(): void {
		add_action( 'woocommerce_checkout_create_order', [ $this, 'on_classic_order' ], 30, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'on_block_order' ], 8, 1 );
	}

	public function on_classic_order( mixed $order ): void {
		$this->write( $order );
	}

	public function on_block_order( mixed $order ): void {
		if ( $this->write( $order ) && method_exists( $order, 'save' ) ) {
			$order->save();
		}
	}

	private function write( mixed $order ): bool {
		if ( ! is_object( $order ) || ! method_exists( $order, 'set_shipping_address_2' ) || '' === trim( (string) $order->get_shipping_country() ) ) {
			return false;
		}
		$cart   = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->cart ?? null ) : null;
		$second = is_object( $cart ) ? self::second_line( (array) $cart->get_cart(), (string) $order->get_shipping_city(), (string) $order->get_shipping_address_1(), (string) $order->get_shipping_address_2() ) : null;
		if ( null === $second ) {
			return false;
		}
		$order->set_shipping_address_2( $second );

		return true;
	}

	/**
	 * The second address line with the area in it, or null when there is nothing to add: no area, two
	 * different areas in one order, or an address that names it already.
	 *
	 * @param array<array-key, mixed> $contents
	 */
	public static function second_line( array $contents, string $city, string $address_1, string $address_2 ): ?string {
		$areas = [];
		foreach ( $contents as $item ) {
			$context = is_array( $item ) ? CustomerCartContext::fromCartItem( $item ) : null;
			$place   = null !== $context && $context->isDelivery() ? ( $context->delivery_address?->matching ?? $context->matching_location ) : null;
			if ( null !== $place && '' !== $place->area ) {
				$areas[ $place->area_identity ] = $place->area;
			}
		}
		if ( 1 !== count( $areas ) ) {
			return null;
		}
		$area    = (string) reset( $areas );
		$written = ' ' . (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', mb_strtolower( $address_1 . ' ' . $address_2 . ' ' . $city ) ) . ' ';
		$wanted  = ' ' . trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', mb_strtolower( $area ) ) ) . ' ';
		if ( str_contains( $written, $wanted ) ) {
			return null;
		}

		return '' === trim( $address_2 ) ? $area : $area . ', ' . trim( $address_2 );
	}
}
