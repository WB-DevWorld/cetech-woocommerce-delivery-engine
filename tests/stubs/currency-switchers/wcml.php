<?php

declare(strict_types=1);

// A shopper who pays in cedis.
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency(): string {
		return 'GHS';
	}
}

function wcml_is_multi_currency_on(): bool {
	return empty( $GLOBALS['fake_wcml_off'] );
}

// Rounds up to 5 and takes a pesewa off.
$GLOBALS['woocommerce_wpml'] = (object) [
	'multi_currency' => new class() {
		public object $prices;

		public function __construct() {
			$this->prices = new class() {
				public function raw_price_filter( mixed $price ): float {
					return ceil( $price * 10.0 / 5 + 0.0001 ) * 5 - 0.01;
				}
			};
		}

		public function get_exchange_rates(): array {
			return [ 'USD' => 1, 'GHS' => '10.00333' ];
		}
	},
];
