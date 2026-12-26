<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Currency;

use CetechDeliveryEngine\Application\Currency\CurrencySwitcher;

/**
 * FOX – Currency Switcher Professional for WooCommerce, also known as WOOCS.
 *
 * It works in one of two ways, chosen in its setting "Is multiple allowed":
 * - on: PHP sees product prices and shipping costs in the shopper's currency, and orders are made in it;
 * - off: PHP sees the shop's own currency, and only the printed price is converted.
 */
final class WoocsCurrencySwitcher implements CurrencySwitcher {

	private function __construct( private readonly object $woocs ) {
	}

	public static function detect(): ?self {
		$woocs = $GLOBALS['WOOCS'] ?? null;

		return is_object( $woocs ) && method_exists( $woocs, 'get_currencies' ) && isset( $woocs->current_currency, $woocs->default_currency )
			? new self( $woocs )
			: null;
	}

	public function cart_currency(): string {
		return (string) ( $this->sells_in_other_currencies() ? $this->woocs->current_currency : $this->woocs->default_currency );
	}

	public function base_currency(): string {
		return (string) $this->woocs->default_currency;
	}

	public function rates(): array {
		$rates = [];

		foreach ( (array) $this->woocs->get_currencies() as $code => $currency ) {
			$rate = is_array( $currency ) ? ( $currency['rate'] ?? null ) : null;

			if ( is_numeric( $rate ) ) {
				$rates[ strtoupper( (string) $code ) ] = (float) $rate;
			}
		}

		return $rates;
	}

	public function converts_shipping_rates(): bool {
		return $this->sells_in_other_currencies();
	}

	public function converted_shipping_cost( float $cost ): ?float {
		return null;
	}

	public function connect(): void {
	}

	private function sells_in_other_currencies(): bool {
		return ! empty( $this->woocs->is_multiple_allowed );
	}
}
