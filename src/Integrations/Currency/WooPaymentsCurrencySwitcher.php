<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Currency;

use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;

/**
 * The multi-currency part of WooPayments. It converts a shipping cost while the shipping method adds it,
 * and asks a filter first in version 10.10 and later.
 */
final class WooPaymentsCurrencySwitcher extends StoreCurrencySwitcher {

	public static function detect(): ?self {
		$features = 'WC_Payments_Features';

		return function_exists( 'WC_Payments_Multi_Currency' )
			&& self::has( $features, 'is_customer_multi_currency_enabled' )
			&& call_user_func( [ $features, 'is_customer_multi_currency_enabled' ] )
			? new self()
			: null;
	}

	public function rates(): array {
		$rates = [];

		foreach ( (array) $this->main()?->get_enabled_currencies() as $currency ) {
			$rates[ $currency->get_code() ] = $currency->get_rate();
		}

		return $this->with_base( $rates );
	}

	public function converts_shipping_rates(): bool {
		return ! self::has( 'WCPay\\MultiCurrency\\Compatibility', 'should_convert_shipping_amount' );
	}

	public function converted_shipping_cost( float $cost ): ?float {
		return $this->main()?->get_price( $cost, 'shipping' );
	}

	public function connect(): void {
		add_filter(
			'wcpay_multi_currency_should_convert_shipping_amount',
			static fn ( mixed $convert, mixed $method = null ): mixed => $method instanceof SelectedOfferShippingMethod ? false : $convert,
			10,
			2
		);
	}

	private function main(): ?object {
		return function_exists( 'WC_Payments_Multi_Currency' ) ? WC_Payments_Multi_Currency() : null;
	}
}
