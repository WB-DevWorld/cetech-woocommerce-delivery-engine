<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Currency;

/**
 * CURCY – Multi Currency for WooCommerce (WooCommerce Multi Currency), free and premium.
 *
 * It leaves out the shipping methods named in its filter. Without its setting "Enable Multi-Currency
 * for Checkout" it goes back to the shop's own currency on the checkout page.
 */
final class CurcyCurrencySwitcher extends StoreCurrencySwitcher {

	private function __construct( private readonly object $data ) {
	}

	public static function detect(): ?self {
		foreach ( [ 'WOOMULTI_CURRENCY_Data', 'WOOMULTI_CURRENCY_F_Data' ] as $class ) {
			$data = self::has( $class, 'get_ins' ) ? $class::get_ins() : null;

			if ( is_object( $data ) && method_exists( $data, 'get_list_currencies' ) && method_exists( $data, 'get_enable' ) && $data->get_enable() ) {
				return new self( $data );
			}
		}

		return null;
	}

	public function base_currency(): string {
		return method_exists( $this->data, 'get_default_currency' ) ? (string) $this->data->get_default_currency() : parent::base_currency();
	}

	public function rates(): array {
		return $this->with_base( array_map( static fn ( mixed $currency ): mixed => is_array( $currency ) ? ( $currency['rate'] ?? null ) : null, (array) $this->data->get_list_currencies() ) );
	}

	public function connect(): void {
		$this->leave_our_method_alone( 'wmc_excluded_shipping_methods_from_converting' );
	}
}
