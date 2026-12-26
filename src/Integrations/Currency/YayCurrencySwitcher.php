<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Currency;

/** YayCurrency – WooCommerce Multi-Currency Switcher. It leaves out the shipping methods named in its filter. */
final class YayCurrencySwitcher extends StoreCurrencySwitcher {

	private const HELPER = 'Yay_Currency\\Helpers\\YayCurrencyHelper';

	public static function detect(): ?self {
		return self::has( self::HELPER, 'converted_currency', 'get_rate_fee' ) ? new self() : null;
	}

	public function rates(): array {
		$rates = [];

		foreach ( (array) call_user_func( [ self::HELPER, 'converted_currency' ] ) as $currency ) {
			if ( isset( $currency['currency'], $currency['rate'], $currency['fee'] ) ) {
				$rates[ $currency['currency'] ] = call_user_func( [ self::HELPER, 'get_rate_fee' ], $currency );
			}
		}

		return $this->with_base( $rates );
	}

	public function connect(): void {
		$this->leave_our_method_alone( 'YayCurrency/Detect/Ignore/ShippingMethods' );
	}
}
