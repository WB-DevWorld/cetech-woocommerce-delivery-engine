<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Currency;

/**
 * Stops a currency switcher from converting a delivery price a second time.
 *
 * A switcher takes every shipping cost to be in the shop's own currency and multiplies it. Our price
 * is already in the shopper's currency, so it is handed over in the shop's own currency, and what
 * comes back is set to the exact price: WooCommerce rounds in between, and 50 would become 49.98.
 */
final class ConvertedShippingRates {

	/** @var array<string, array{price: string, handed_over: string}> By rate id, for this request. */
	private static array $prices = [];

	/** The cost to give to WooCommerce for a delivery price in the currency of the cart. */
	public static function hand_over( string $rate_id, string $price ): string {
		$cart = ShopCurrency::of_cart();
		$shop = ShopCurrency::of_shop();

		if ( $cart === $shop ) {
			unset( self::$prices[ $rate_id ] );
			return $price;
		}

		$own  = true === ShopCurrency::switcher()?->converts_shipping_rates() ? ShopCurrency::convert_price( $price, $cart, $shop ) : null;
		$cost = $own ?? $price;

		self::$prices[ $rate_id ] = [ 'price' => $price, 'handed_over' => $cost ];

		// After every other plugin, the switchers included. A shop with one currency never gets here, so
		// its rates pass through no extra step: the saved-quote engine refuses filters it doesn't know.
		// WordPress keeps one copy, however often it is added.
		add_filter( 'woocommerce_package_rates', [ self::class, 'restore' ], PHP_INT_MAX, 1 );

		return $cost;
	}

	/**
	 * @param mixed $rates
	 * @return mixed
	 */
	public static function restore( mixed $rates ): mixed {
		foreach ( is_array( $rates ) ? $rates : [] as $rate ) {
			$known = is_object( $rate ) && method_exists( $rate, 'set_cost' ) ? ( self::$prices[ $rate->get_id() ] ?? null ) : null;

			if ( null === $known || ! self::is_only_converted( (float) $rate->get_cost(), $known ) ) {
				continue;
			}

			$had_tax = [] !== $rate->get_taxes();
			$rate->set_cost( wc_format_decimal( (float) $known['price'] ) );

			if ( $had_tax ) {
				$rate->set_taxes( \WC_Tax::calc_shipping_tax( (float) $known['price'], \WC_Tax::get_shipping_tax_rates() ) );
			}
		}

		return $rates;
	}

	/**
	 * Another plugin may have changed the price on purpose, such as a discount. That stays.
	 *
	 * With a switcher we don't know, nobody can tell a conversion from a discount, and a price in the
	 * shopper's currency would be converted again. Only a price that was made free stays.
	 *
	 * @param array{price: string, handed_over: string} $known
	 */
	private static function is_only_converted( float $cost, array $known ): bool {
		$switcher = ShopCurrency::switcher();

		if ( null === $switcher ) {
			return $cost > 0;
		}

		$handed_over = (float) $known['handed_over'];
		$by_rate     = ShopCurrency::convert( $known['handed_over'], ShopCurrency::of_shop(), ShopCurrency::of_cart() );
		$by_switcher = $switcher->converted_shipping_cost( $handed_over );

		return abs( $cost - $handed_over ) < 0.0001
			|| ( null !== $by_rate && abs( $cost - $by_rate ) < 0.02 )
			|| ( null !== $by_switcher && abs( $cost - $by_switcher ) < 0.02 );
	}
}
