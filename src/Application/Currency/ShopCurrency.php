<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Currency;

/**
 * The one place that knows which currency an amount is in.
 *
 * A Delivery Charge has its own currency. The cart has the currency the shopper pays in. An amount
 * goes from the first to the second once, here. Without a currency switcher both are the shop's own
 * currency, and every method gives back what WooCommerce says.
 */
final class ShopCurrency {

	private static ?CurrencySwitcher $switcher = null;

	public static function use_switcher( ?CurrencySwitcher $switcher ): void {
		self::$switcher = $switcher;
		$switcher?->connect();
	}

	public static function switcher(): ?CurrencySwitcher {
		return self::$switcher;
	}

	/** Currency of cart amounts, delivery prices and new orders in this request. */
	public static function of_cart( string $without_woocommerce = '' ): string {
		$currency = null === self::$switcher ? '' : strtoupper( self::$switcher->cart_currency() );

		if ( '' !== $currency ) {
			return $currency;
		}

		return function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : $without_woocommerce;
	}

	/** Currency of amounts that are saved in the shop, such as a product's price. */
	public static function of_shop(): string {
		return strtoupper( trim( null === self::$switcher ? (string) get_option( 'woocommerce_currency', '' ) : self::$switcher->base_currency() ) );
	}

	/**
	 * Other currencies whose amounts can be turned into this one, the shop's own first.
	 *
	 * @return list<string>
	 */
	public static function convertible_to( string $currency ): array {
		$rates = self::rates();

		if ( ! isset( $rates[ $currency ] ) ) {
			return [];
		}

		unset( $rates[ $currency ] );
		$shop  = self::of_shop();
		$codes = array_keys( $rates );
		usort( $codes, static fn ( string $a, string $b ): int => ( $b === $shop ) <=> ( $a === $shop ) );

		return $codes;
	}

	/** Not rounded. Null when there is no rate between the two. */
	public static function convert( string $amount, string $from, string $to ): ?float {
		if ( $from === $to ) {
			return (float) $amount;
		}

		$rates = self::rates();

		return isset( $rates[ $from ], $rates[ $to ] ) && is_numeric( $amount ) ? (float) $amount / $rates[ $from ] * $rates[ $to ] : null;
	}

	/** Rounded to what the shop can charge, with the four decimals that delivery amounts are kept in. */
	public static function convert_price( string $amount, string $from, string $to ): ?string {
		$converted = self::convert( $amount, $from, $to );

		return null === $converted ? null : number_format( round( $converted, self::decimals() ), 4, '.', '' );
	}

	/** Rounded up to an amount that can be reached, so an order just below the limit stays below it. */
	public static function convert_limit( string $amount, string $from, string $to ): ?string {
		$converted = self::convert( $amount, $from, $to );
		$step      = 10 ** self::decimals();

		// Without the inner rounding, 100.00 could become 100.01 through binary arithmetic.
		return null === $converted ? null : number_format( ceil( round( $converted * $step, 6 ) ) / $step, 4, '.', '' );
	}

	private static function decimals(): int {
		return function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
	}

	/**
	 * An amount of an order or a Delivery Charge, printed as it is, with the sign of its own currency.
	 *
	 * A switcher prints every price with the sign of the currency on screen, and may convert it. For
	 * cash to collect on an order in cedis that would be a dollar sign.
	 */
	public static function price_html( string|float $amount, string $currency = '' ): string {
		$args = '' === $currency ? [] : [ 'currency' => $currency ];

		if ( null === self::$switcher || '' === $currency ) {
			return (string) wc_price( $amount, $args );
		}

		$as_it_is = static fn ( mixed $converted, mixed $original = null ): mixed => null === $original ? $converted : abs( (float) $original );
		$own_sign = static fn ( mixed $sign ): mixed => get_woocommerce_currency_symbols()[ strtoupper( $currency ) ] ?? $sign;

		add_filter( 'raw_woocommerce_price', $as_it_is, PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_currency_symbol', $own_sign, PHP_INT_MAX );

		try {
			return (string) wc_price( $amount, $args );
		} finally {
			remove_filter( 'raw_woocommerce_price', $as_it_is, PHP_INT_MAX );
			remove_filter( 'woocommerce_currency_symbol', $own_sign, PHP_INT_MAX );
		}
	}

	/** Changes when the shopper's currency or its rate does. Null without a currency switcher. */
	public static function fingerprint(): ?string {
		return null === self::$switcher ? null : self::of_cart() . '@' . ( self::rates()[ self::of_cart() ] ?? '?' );
	}

	/** @return array<string, float> */
	private static function rates(): array {
		$rates = null === self::$switcher ? [] : self::$switcher->rates();

		return array_filter( $rates, static fn ( float $rate ): bool => is_finite( $rate ) && $rate > 0 );
	}
}
