<?php

declare(strict_types=1);

// A shopper who pays in cedis.
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency(): string {
		return 'GHS';
	}
}

final class WOOMULTI_CURRENCY_F_Data {
	public static function get_ins(): self {
		return new self();
	}

	public function get_enable(): int {
		return 1;
	}

	public function get_default_currency(): string {
		return 'USD';
	}

	public function get_list_currencies(): array {
		return [ 'USD' => [ 'rate' => 1 ], 'GHS' => [ 'rate' => '10.00333' ] ];
	}
}
