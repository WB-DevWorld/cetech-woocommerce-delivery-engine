<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipping;

use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\WooCommerceRegions;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;

/**
 * Business-language check that WooCommerce shipping can show Delivery Engine fees.
 */
final class WooCommerceShippingReadiness {

	public function __construct(
		private readonly Requirements $requirements,
		/** @var (\Closure(string, string): bool)|null Country and region => is the method in the zone that WooCommerce picks? */
		private readonly ?\Closure $offered_in = null
	) {
	}

	public function is_ready(): bool {
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'cetech_de_woocommerce_shipping_configured', null );
			if ( is_bool( $filtered ) ) {
				return $filtered;
			}
		}

		if ( ! $this->requirements->is_woocommerce_active() ) {
			return false;
		}

		return $this->method_is_assigned_to_a_zone();
	}

	/**
	 * The regions of the shop's own country whose orders WooCommerce sends to a zone without the method.
	 * It takes the first zone that fits an address, so one zone with the method is not always enough.
	 *
	 * @return array{missing: list<string>, all: bool} Names, and whether no region at all is covered.
	 */
	public function regions_without_method(): array {
		$countries = $this->requirements->is_woocommerce_active() && function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->countries ?? null ) : null;
		if ( ! is_object( $countries ) || ! method_exists( $countries, 'get_base_country' ) ) {
			return [ 'missing' => [], 'all' => false ];
		}

		$country = (string) $countries->get_base_country();
		$regions = WooCommerceRegions::shown( $country );
		$regions = [] === $regions ? [ '' => $country ] : $regions;
		$missing = array_filter( $regions, fn ( $region ): bool => ! $this->is_offered_in( $country, (string) $region ), ARRAY_FILTER_USE_KEY );

		return [ 'missing' => array_values( $missing ), 'all' => count( $missing ) === count( $regions ) ];
	}

	public function settings_url(): string {
		if ( ! $this->requirements->is_woocommerce_active() ) {
			return admin_url( 'plugins.php' );
		}

		return admin_url( 'admin.php?page=wc-settings&tab=shipping' );
	}

	public function status_label(): string {
		return $this->is_ready()
			? __( 'Ready', 'cetech-woocommerce-delivery-engine' )
			: __( 'Action needed', 'cetech-woocommerce-delivery-engine' );
	}

	public function explanation(): string {
		if ( $this->is_ready() ) {
			return __( 'The CETECH Delivery shipping method is assigned to a WooCommerce shipping zone.', 'cetech-woocommerce-delivery-engine' );
		}

		if ( ! $this->requirements->is_woocommerce_active() ) {
			return __( 'WooCommerce must be active before delivery fees can appear at checkout.', 'cetech-woocommerce-delivery-engine' );
		}

		return __( 'Add the CETECH Delivery shipping method to a WooCommerce shipping zone so customers can see delivery fees at checkout. In Add shipping method, choose Delivery. It is listed there while WooCommerce and this plugin are active, including before checkout is activated.', 'cetech-woocommerce-delivery-engine' );
	}

	private function method_is_assigned_to_a_zone(): bool {
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return false;
		}

		$method_id = SelectedOfferShippingMethod::METHOD_ID;

		if ( class_exists( 'WC_Shipping_Zones' ) && method_exists( 'WC_Shipping_Zones', 'get_zones' ) ) {
			$zones = \WC_Shipping_Zones::get_zones();
			if ( is_array( $zones ) ) {
				foreach ( $zones as $zone ) {
					if ( $this->zone_has_method( $zone['shipping_methods'] ?? [], $method_id ) ) {
						return true;
					}
				}
			}
		}

		if ( class_exists( 'WC_Shipping_Zone' ) ) {
			$rest_of_world = new \WC_Shipping_Zone( 0 );
			if ( method_exists( $rest_of_world, 'get_shipping_methods' ) && $this->zone_has_method( $rest_of_world->get_shipping_methods(), $method_id ) ) {
				return true;
			}
		}

		return false;
	}

	private function is_offered_in( string $country, string $region ): bool {
		if ( null !== $this->offered_in ) {
			return ( $this->offered_in )( $country, $region );
		}
		if ( ! class_exists( 'WC_Shipping_Zones' ) || ! method_exists( 'WC_Shipping_Zones', 'get_zone_matching_package' ) ) {
			return true;
		}

		$zone = \WC_Shipping_Zones::get_zone_matching_package(
			[ 'destination' => [ 'country' => $country, 'state' => $region, 'postcode' => '' ] ]
		);

		// Only methods that are switched on.
		return $this->zone_has_method( $zone->get_shipping_methods( true ), SelectedOfferShippingMethod::METHOD_ID );
	}

	/**
	 * @param mixed $methods
	 */
	private function zone_has_method( mixed $methods, string $method_id ): bool {
		if ( ! is_array( $methods ) ) {
			return false;
		}

		foreach ( $methods as $method ) {
			$id = is_object( $method ) ? (string) ( $method->id ?? '' ) : (string) ( $method['id'] ?? '' );
			$enabled = true;
			if ( is_object( $method ) && method_exists( $method, 'is_enabled' ) ) {
				$enabled = (bool) $method->is_enabled();
			} elseif ( is_object( $method ) && isset( $method->enabled ) ) {
				$enabled = 'yes' === (string) $method->enabled || true === $method->enabled;
			} elseif ( is_array( $method ) && isset( $method['enabled'] ) ) {
				$enabled = 'yes' === (string) $method['enabled'] || true === $method['enabled'];
			}

			if ( $method_id === $id && $enabled ) {
				return true;
			}
		}

		return false;
	}
}
