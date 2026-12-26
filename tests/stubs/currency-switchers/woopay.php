<?php

declare(strict_types=1);

namespace WCPay\MultiCurrency {
	final class Compatibility {
		public function should_convert_shipping_amount(): bool {
			return true;
		}
	}
}

namespace {
	final class WC_Payments_Features {
		public static function is_customer_multi_currency_enabled(): bool {
			return true;
		}
	}

	function WC_Payments_Multi_Currency(): object {
		return new class() {
			public function get_enabled_currencies(): array {
				$currency = static fn ( string $code, float $rate ): object => new class( $code, $rate ) {
					public function __construct( private string $code, private float $rate ) {
					}

					public function get_code(): string {
						return $this->code;
					}

					public function get_rate(): float {
						return $this->rate;
					}
				};

				return [ 'USD' => $currency( 'USD', 1.0 ), 'GHS' => $currency( 'GHS', 10.00333 ) ];
			}
		};
	}
}
