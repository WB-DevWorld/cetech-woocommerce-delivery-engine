<?php

declare(strict_types=1);

namespace Yay_Currency\Helpers;

final class YayCurrencyHelper {
	public static function converted_currency(): array {
		$no_fee = [ 'type' => 'fixed', 'value' => '0' ];

		return [ [ 'currency' => 'USD', 'rate' => '1', 'fee' => $no_fee ], [ 'currency' => 'GHS', 'rate' => '10.00333', 'fee' => $no_fee ] ];
	}

	public static function get_rate_fee( array $currency ): float {
		return (float) $currency['rate'] + (float) $currency['fee']['value'];
	}
}
