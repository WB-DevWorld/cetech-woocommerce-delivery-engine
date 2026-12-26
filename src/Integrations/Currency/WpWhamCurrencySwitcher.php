<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Currency;

use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;

/** Currency Switcher for WooCommerce, by WP Wham. Its filter decides for each shipping rate whether it converts it. */
final class WpWhamCurrencySwitcher extends StoreCurrencySwitcher {

	public static function detect(): ?self {
		return function_exists( 'alg_get_enabled_currencies' )
			&& function_exists( 'alg_wc_cs_get_currency_exchange_rate' )
			&& 'yes' === get_option( 'alg_wc_currency_switcher_enabled', 'yes' )
			? new self()
			: null;
	}

	public function rates(): array {
		$rates = [];

		if ( function_exists( 'alg_get_enabled_currencies' ) && function_exists( 'alg_wc_cs_get_currency_exchange_rate' ) ) {
			foreach ( (array) alg_get_enabled_currencies() as $code ) {
				$rates[ (string) $code ] = alg_wc_cs_get_currency_exchange_rate( $code );
			}
		}

		return $this->with_base( $rates );
	}

	public function connect(): void {
		add_filter(
			'wpw_currency_switcher_adjust_package_rate',
			static fn ( mixed $adjust, mixed $rate = null ): mixed => $rate instanceof \WC_Shipping_Rate && SelectedOfferShippingMethod::METHOD_ID === $rate->get_method_id() ? false : $adjust,
			10,
			2
		);
	}
}
