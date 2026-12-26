<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Currency;

/**
 * Price Based on Country for WooCommerce. The shopper's country decides the pricing zone, and the zone
 * the currency. Shipping costs are only converted when its setting for that is on.
 */
final class PriceBasedOnCountrySwitcher extends StoreCurrencySwitcher {

	private const ZONES = 'WCPBC_Pricing_Zones';

	public static function detect(): ?self {
		return function_exists( 'wcpbc_the_zone' ) && self::has( self::ZONES, 'get_currency_rates' ) ? new self() : null;
	}

	public function rates(): array {
		$rates = (array) call_user_func( [ self::ZONES, 'get_currency_rates' ] );
		$zone  = $this->zone();

		// Two zones can have the same currency at another rate. The shopper's own zone decides.
		if ( null !== $zone && $this->base_currency() !== $zone->get_currency() ) {
			$rates[ $zone->get_currency() ] = $zone->get_exchange_rate();
		}

		return $this->with_base( $rates );
	}

	public function converts_shipping_rates(): bool {
		return null !== $this->zone() && 'yes' === get_option( 'wc_price_based_country_shipping_exchange_rate', 'no' );
	}

	public function converted_shipping_cost( float $cost ): ?float {
		$round = (bool) apply_filters( 'wc_price_based_country_round_rate_cost', ! wc_prices_include_tax() );

		return $this->converts_shipping_rates() ? (float) $this->zone()?->get_exchange_rate_price( $cost, $round, 'shipping' ) : null;
	}

	private function zone(): ?object {
		$zone = function_exists( 'wcpbc_the_zone' ) ? wcpbc_the_zone() : null;

		return is_object( $zone ) && method_exists( $zone, 'get_exchange_rate_price' ) ? $zone : null;
	}
}
