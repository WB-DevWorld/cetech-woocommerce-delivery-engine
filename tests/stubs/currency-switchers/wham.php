<?php

declare(strict_types=1);

// A shopper who pays in cedis.
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency(): string {
		return 'GHS';
	}
}

function alg_get_enabled_currencies(): array {
	return [ 'USD', 'GHS' ];
}

function alg_wc_cs_get_currency_exchange_rate( string $code ): mixed {
	return 'GHS' === $code ? '10.00333' : 1;
}
