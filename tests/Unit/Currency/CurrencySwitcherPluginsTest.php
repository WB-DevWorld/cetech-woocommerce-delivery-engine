<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Currency;

use CetechDeliveryEngine\Application\Currency\ConvertedShippingRates;
use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Bootstrap\Module\CurrencyModule;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;
use CetechDeliveryEngine\Integrations\Currency\AeliaCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\CurcyCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\PriceBasedOnCountrySwitcher;
use CetechDeliveryEngine\Integrations\Currency\WcmlCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\WooPaymentsCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\WpcCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\WpWhamCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\YayCurrencySwitcher;
use PHPUnit\Framework\TestCase;

/**
 * Each connected plugin, as a small copy of the parts we call. The copies follow the source of the
 * versions named in docs/architecture/INTEGRATIONS.md.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CurrencySwitcherPluginsTest extends TestCase {

	/** @dataProvider plugins */
	public function test_a_plugin_is_recognised_and_its_rate_is_used( string $plugin, string $class, bool $converts ): void {
		$this->shop_with( $plugin );

		self::assertInstanceOf( $class, ShopCurrency::switcher() );
		self::assertSame( 'USD', ShopCurrency::of_shop() );
		self::assertSame( '30.0200', ShopCurrency::convert_price( '3.001', 'USD', 'GHS' ) );
		self::assertSame( $converts, ShopCurrency::switcher()->converts_shipping_rates() );
	}

	/** @return array<string, array{string, class-string, bool}> */
	public static function plugins(): array {
		return [
			'WPML'                   => [ 'wcml', WcmlCurrencySwitcher::class, true ],
			'CURCY'                  => [ 'curcy', CurcyCurrencySwitcher::class, false ],
			'YayCurrency'            => [ 'yay', YayCurrencySwitcher::class, false ],
			'WP Wham'                => [ 'wham', WpWhamCurrencySwitcher::class, false ],
			'WPC'                    => [ 'wpc', WpcCurrencySwitcher::class, true ],
			'Price Based on Country' => [ 'zone', PriceBasedOnCountrySwitcher::class, true ],
			'WooPayments'            => [ 'woopay', WooPaymentsCurrencySwitcher::class, false ],
			'Aelia'                  => [ 'aelia', AeliaCurrencySwitcher::class, true ],
		];
	}

	/** @dataProvider filters_that_leave_a_method_out */
	public function test_our_method_is_left_out_of_the_plugins_conversion( string $plugin, string $filter ): void {
		$this->shop_with( $plugin );

		self::assertSame( [ 'theirs', SelectedOfferShippingMethod::METHOD_ID ], apply_filters( $filter, [ 'theirs' ] ) );
	}

	/** @return array<string, array{string, string}> */
	public static function filters_that_leave_a_method_out(): array {
		return [
			'CURCY'       => [ 'curcy', 'wmc_excluded_shipping_methods_from_converting' ],
			'YayCurrency' => [ 'yay', 'YayCurrency/Detect/Ignore/ShippingMethods' ],
		];
	}

	public function test_a_plugin_that_asks_per_rate_leaves_only_ours_alone(): void {
		$this->shop_with( 'wham' );

		self::assertFalse( apply_filters( 'wpw_currency_switcher_adjust_package_rate', true, $this->rate( 30.0 ) ) );
		self::assertTrue( apply_filters( 'wpw_currency_switcher_adjust_package_rate', true, $this->rate( 30.0, 'flat_rate' ) ) );
	}

	public function test_wpml_multicurrency_that_is_switched_off_is_not_used(): void {
		$GLOBALS['fake_wcml_off'] = true;
		$this->shop_with( 'wcml' );

		self::assertNull( ShopCurrency::switcher() );
	}

	public function test_wpml_converts_the_prices_that_the_product_page_asks_for_later(): void {
		$this->shop_with( 'wcml' );

		self::assertSame(
			[ 'other_plugin', 'cetech_de_matching_location_options', 'cetech_de_variation_delivery_options', 'cetech_de_embed_delivery_options' ],
			apply_filters( 'wcml_multi_currency_ajax_actions', [ 'other_plugin' ] )
		);
	}

	public function test_wpml_rounds_twice_and_the_shopper_still_pays_the_exact_price(): void {
		$this->shop_with( 'wcml' );
		self::assertSame( '3.0000', ConvertedShippingRates::hand_over( 'ours', '30.0000' ) );

		$rates = apply_filters( 'woocommerce_package_rates', [ 'ours' => $this->rate( 34.99 ) ] );
		self::assertSame( 30.0, (float) $rates['ours']->get_cost() );

		$switcher = ShopCurrency::switcher();
		self::assertInstanceOf( WcmlCurrencySwitcher::class, $switcher );
		$packages = [ [ 'rates' => [ 'ours' => $rates['ours'], 'flat' => $this->rate( 12.0, 'flat_rate' ) ] ] ];
		$switcher->remember_costs( $packages );
		$packages[0]['rates']['ours']->set_cost( 34.99 );
		$packages[0]['rates']['flat']->set_cost( 14.99 );
		$switcher->put_costs_back( $packages );

		self::assertSame( 30.0, (float) $packages[0]['rates']['ours']->get_cost() );
		self::assertSame( 14.99, (float) $packages[0]['rates']['flat']->get_cost(), 'other shipping methods keep the rounding' );
	}

	public function test_the_shoppers_own_country_decides_between_two_zones_with_one_currency(): void {
		$this->shop_with( 'zone' );
		$GLOBALS['fake_zone_rate'] = 12.0;

		self::assertSame( 12.0, ShopCurrency::switcher()?->rates()['GHS'] );
	}

	private function shop_with( string $plugin ): void {
		$GLOBALS['cetech_de_test_options']['woocommerce_currency'] = 'USD';
		require __DIR__ . '/../../stubs/currency-switchers/' . $plugin . '.php';
		require_once __DIR__ . '/../../stubs/currency-switchers/shipping-rate.php';
		( new CurrencyModule() )->connect();
	}

	private function rate( float $cost, string $method = SelectedOfferShippingMethod::METHOD_ID ): \WC_Shipping_Rate {
		return new \WC_Shipping_Rate( 'ours', $method, $cost );
	}
}
