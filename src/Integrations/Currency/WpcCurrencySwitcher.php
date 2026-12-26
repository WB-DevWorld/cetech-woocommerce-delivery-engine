<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Currency;

/** WPC Multi Currency for WooCommerce, by WPClever. It converts and rounds every shipping cost. */
final class WpcCurrencySwitcher extends StoreCurrencySwitcher {

	private const HELPER = 'Wpcmc_Helper';

	public static function detect(): ?self {
		return self::has( self::HELPER, 'get_active_currencies', 'convert', 'round_price' ) ? new self() : null;
	}

	public function rates(): array {
		return $this->with_base( array_column( (array) call_user_func( [ self::HELPER, 'get_active_currencies' ] ), 'rate', 'code' ) );
	}

	public function converts_shipping_rates(): bool {
		return true;
	}

	public function converted_shipping_cost( float $cost ): float {
		return (float) call_user_func( [ self::HELPER, 'round_price' ], call_user_func( [ self::HELPER, 'convert' ], $cost ) );
	}
}
