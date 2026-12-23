<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping;

/**
 * The address WooCommerce uses to find the shipping zone of a pickup package.
 *
 * Pickup has no delivery address, and a blank one only ever matches "Locations not covered by your
 * other zones". When the Delivery method is not there, the shop's own address finds the shop's zone.
 */
final class PickupZoneDestination {

	/**
	 * @param array<string, string> $blank The pickup package's empty destination.
	 * @return array<string, string>
	 */
	public static function resolve( array $blank ): array {
		if ( ! function_exists( 'wc_get_shipping_zone' ) || ! function_exists( 'WC' ) || ! is_object( WC()->countries ?? null ) || self::has_method( $blank ) ) {
			return $blank;
		}
		$countries = WC()->countries;
		$shop      = array_merge(
			$blank,
			[
				'country'  => (string) $countries->get_base_country(),
				'state'    => (string) $countries->get_base_state(),
				'postcode' => (string) $countries->get_base_postcode(),
			]
		);

		return self::has_method( $shop ) ? $shop : $blank;
	}

	/** @param array<string, string> $destination */
	private static function has_method( array $destination ): bool {
		foreach ( wc_get_shipping_zone( [ 'destination' => $destination ] )->get_shipping_methods( true ) as $method ) {
			if ( SelectedOfferShippingMethod::METHOD_ID === $method->id ) {
				return true;
			}
		}

		return false;
	}
}
