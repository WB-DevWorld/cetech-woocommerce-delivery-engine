<?php

declare(strict_types=1);

// A shopper who pays in cedis.
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency(): string {
		return 'GHS';
	}
}

if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( string $hook ): bool {
		return ! empty( $GLOBALS['cetech_de_test_filters'][ $hook ] );
	}
}

// A stand-in: this paid plugin was never at hand. It follows support article 3000048680.
$GLOBALS['woocommerce-aelia-currencyswitcher'] = new class() {
	public function enabled_currencies(): array {
		return [ 'USD', 'GHS' ];
	}
};

add_filter(
	'wc_aelia_cs_convert',
	static fn ( mixed $amount, string $from, string $to ): float => round( $amount * ( 'GHS' === $to ? 10.00333 : 1 ), 2 ),
	10,
	3
);
