<?php

declare(strict_types=1);

// A shopper who pays in cedis.
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency(): string {
		return 'GHS';
	}
}

final class WCPBC_Pricing_Zones {
	public static function get_currency_rates(): array {
		return [ 'GHS' => 9.0 ];
	}
}

function wcpbc_the_zone(): object {
	return new class() {
		public function get_currency(): string {
			return 'GHS';
		}

		public function get_exchange_rate(): float {
			return $GLOBALS['fake_zone_rate'] ?? 10.00333;
		}

		public function get_exchange_rate_price( mixed $price, bool $round, string $context ): float {
			return round( $price * $this->get_exchange_rate(), 2 );
		}
	};
}

$GLOBALS['cetech_de_test_options']['wc_price_based_country_shipping_exchange_rate'] = 'yes';
