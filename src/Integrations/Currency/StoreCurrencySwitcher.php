<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Currency;

use CetechDeliveryEngine\Application\Currency\CurrencySwitcher;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;

/**
 * What most currency switchers have in common: they take saved amounts to be in the currency of
 * WooCommerce's settings, and get_woocommerce_currency() gives the currency the shopper pays in.
 */
abstract class StoreCurrencySwitcher implements CurrencySwitcher {

	public function cart_currency(): string {
		return '';
	}

	public function base_currency(): string {
		return (string) get_option( 'woocommerce_currency', '' );
	}

	public function converts_shipping_rates(): bool {
		return false;
	}

	public function converted_shipping_cost( float $cost ): ?float {
		return null;
	}

	public function connect(): void {
	}

	/** Whether another plugin's class is loaded and has these methods. */
	protected static function has( string $class_name, string ...$methods ): bool {
		foreach ( $methods as $method ) {
			if ( ! method_exists( $class_name, $method ) ) {
				return false;
			}
		}

		return true;
	}

	/** Adds our shipping method to a switcher's list of methods whose prices it leaves alone. */
	protected function leave_our_method_alone( string $filter ): void {
		add_filter(
			$filter,
			static fn ( mixed $methods ): array => array_merge( is_array( $methods ) ? $methods : [], [ SelectedOfferShippingMethod::METHOD_ID ] )
		);
	}

	/**
	 * @param array<array-key, mixed> $rates Rate by currency code.
	 * @return array<string, float>
	 */
	protected function with_base( array $rates ): array {
		$clean = [];

		foreach ( $rates as $code => $rate ) {
			if ( is_numeric( $rate ) ) {
				$clean[ strtoupper( (string) $code ) ] = (float) $rate;
			}
		}

		return [ strtoupper( $this->base_currency() ) => 1.0 ] + $clean;
	}
}
