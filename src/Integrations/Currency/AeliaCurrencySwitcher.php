<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Currency;

/**
 * Aelia Currency Switcher for WooCommerce, a paid plugin.
 *
 * Written from its published instructions for other plugins (support article 3000048680) and tried with
 * a stand-in only. It gives no list of rates, so a rate is what it makes of a large round amount.
 */
final class AeliaCurrencySwitcher extends StoreCurrencySwitcher {

	private const AMOUNT = 1000000;

	private function __construct( private readonly object $aelia ) {
	}

	public static function detect(): ?self {
		$aelia = $GLOBALS['woocommerce-aelia-currencyswitcher'] ?? null;

		return is_object( $aelia ) ? new self( $aelia ) : null;
	}

	public function rates(): array {
		$codes = is_callable( [ $this->aelia, 'enabled_currencies' ] ) ? (array) $this->aelia->enabled_currencies() : [];
		$rates = [];

		foreach ( array_unique( array_merge( $codes, [ get_woocommerce_currency() ] ) ) as $code ) {
			$converted              = $this->convert( self::AMOUNT, (string) $code );
			$rates[ (string) $code ] = null === $converted ? null : $converted / self::AMOUNT;
		}

		return $this->with_base( $rates );
	}

	public function converts_shipping_rates(): bool {
		return true;
	}

	public function converted_shipping_cost( float $cost ): ?float {
		return $this->convert( $cost, get_woocommerce_currency() );
	}

	private function convert( float $amount, string $to ): ?float {
		$converted = has_filter( 'wc_aelia_cs_convert' ) ? apply_filters( 'wc_aelia_cs_convert', $amount, $this->base_currency(), $to ) : null;

		return is_numeric( $converted ) ? (float) $converted : null;
	}
}
