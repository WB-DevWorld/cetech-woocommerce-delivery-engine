<?php

declare(strict_types=1);

// A shopper who pays in cedis.
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency(): string {
		return 'GHS';
	}
}

final class Wpcmc_Helper {
	public static function get_active_currencies(): array {
		return [ [ 'code' => 'USD', 'rate' => 1 ], [ 'code' => 'GHS', 'rate' => '10.00333' ] ];
	}

	public static function convert( mixed $price ): float {
		return $price * 10.00333;
	}

	public static function round_price( mixed $price ): float {
		return round( $price );
	}
}
