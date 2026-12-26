<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Currency;

use CetechDeliveryEngine\Application\Currency\ConvertedShippingRates;
use CetechDeliveryEngine\Application\Currency\CurrencySwitcher;
use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleContext;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteResult;
use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Domain\ValueObject\CurrencyCode;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryQuoteRateCardRepository;
use PHPUnit\Framework\TestCase;

/** A delivery price goes from the currency of its charge to the currency of the cart once. */
final class DeliveryPriceCurrencyTest extends TestCase {

	protected function tearDown(): void {
		ShopCurrency::use_switcher( null );
	}

	public function test_a_charge_in_the_shoppers_currency_is_not_converted(): void {
		$this->shopper_pays_in( 'GHS' );

		self::assertSame( '50.0000', $this->quote( 'GHS' )->amount?->amount() );
	}

	public function test_a_shopper_in_another_currency_gets_the_price_converted_once(): void {
		$this->shopper_pays_in( 'USD' );
		$result = $this->quote( 'USD' );

		self::assertSame( '5.0000', $result->amount?->amount() );
		self::assertSame( 'USD', $result->amount->currency()->value() );
	}

	public function test_a_charge_made_in_the_shoppers_currency_wins(): void {
		$this->shopper_pays_in( 'USD' );
		$cards = [ $this->card( 'GHS', '50' ), [ 'id' => 2, 'priority' => 900 ] + $this->card( 'USD', '7' ) ];

		self::assertSame( '7.0000', $this->quote( 'USD', null, [], $cards )->amount?->amount() );
	}

	public function test_a_price_per_item_is_rounded_after_it_is_multiplied(): void {
		$this->shopper_pays_in( 'USD', 3.0 );
		$cards = [ [ 'charge_type' => 'fixed_per_item' ] + $this->card( 'GHS', '1' ) ];

		self::assertSame( '3.0000', $this->quote( 'USD', null, [], $cards, 9 )->amount?->amount() );
	}

	public function test_without_a_switcher_a_charge_in_another_currency_gives_no_price(): void {
		self::assertSame( RateQuoteEngine::ERROR_NO_MATCHING_RATE_CARD, $this->quote( 'USD' )->error_code );
		self::assertNull( ShopCurrency::fingerprint() );
	}

	public function test_a_currency_without_a_usable_rate_gives_no_price(): void {
		$this->shopper_pays_in( 'USD', 0.0 );

		self::assertSame( RateQuoteEngine::ERROR_NO_MATCHING_RATE_CARD, $this->quote( 'USD' )->error_code );
	}

	/** @dataProvider orders_around_a_limit_of_10000_01_cedis */
	public function test_limits_are_compared_in_the_currency_of_the_order( string $currency, string $order_amount, bool $reached ): void {
		$this->shopper_pays_in( $currency, 11.4376850128174 );

		self::assertSame( $reached, '0.0000' === $this->quote( $currency, $order_amount, [ 'free_from_amount' => '10000.01' ] )->amount?->amount() );
		self::assertSame( $reached, $this->quote( $currency, $order_amount, [ 'minimum_amount' => '10000.01' ] )->success );
	}

	/** @return array<string, array{string, string, bool}> */
	public static function orders_around_a_limit_of_10000_01_cedis(): array {
		return [
			'cedis, one pesewa below'           => [ 'GHS', '10000.00', false ],
			'cedis, exactly'                    => [ 'GHS', '10000.01', true ],
			// 874.30 dollars are 9,999.97 cedis, and 874.31 dollars are 10,000.08.
			'dollars, just below'               => [ 'USD', '874.30', false ],
			'dollars, first amount that counts' => [ 'USD', '874.31', true ],
		];
	}

	public function test_the_minimum_order_is_told_in_the_shoppers_currency(): void {
		$this->shopper_pays_in( 'USD' );

		self::assertSame( '20.0000', $this->quote( 'USD', '1', [ 'minimum_amount' => '200' ] )->price_rules?->minimum_amount );
	}

	public function test_the_fee_after_the_order_by_time_is_converted_once(): void {
		$this->shopper_pays_in( 'USD' );

		self::assertSame( '8.0000', $this->quote( 'USD', '1', [ 'order_by_time' => '00:01', 'late_amount' => '80' ] )->amount?->amount() );
	}

	/** @dataProvider heavy_goods_for_a_dollar_shopper */
	public function test_prices_by_weight_are_converted_once_and_the_weight_is_not( string $weight, string $charge_type, int $quantity, string $dollars ): void {
		require_once dirname( __DIR__, 2 ) . '/stubs/woocommerce-product-stub.php';
		$saved = [ $GLOBALS['cetech_de_test_wc_products'] ?? null, $GLOBALS['cetech_de_test_options'] ?? null ];
		$GLOBALS['cetech_de_test_wc_products'][7]                     = new \WC_Product( [ 'weight' => $weight ] );
		$GLOBALS['cetech_de_test_options']['woocommerce_weight_unit'] = 'kg';
		$this->shopper_pays_in( 'USD', 11.4376850128174 );
		$rules = [ 'weight_steps' => [ [ 'from' => '20', 'amount' => '150' ] ], 'weight_unit' => 'kg', 'free_from_amount' => '1000', 'steps_when_free' => '1' ];
		$cards = [ [ 'charge_type' => $charge_type, PriceRules::KEY => $rules ] + $this->card( 'GHS', '50' ) ];

		try {
			$result = $this->quote( 'USD', '10', [], $cards, $quantity, 7 );
			$free   = $this->quote( 'USD', '100', [], $cards, $quantity, 7 );
		} finally {
			[ $GLOBALS['cetech_de_test_wc_products'], $GLOBALS['cetech_de_test_options'] ] = $saved;
		}

		self::assertSame( $dollars, $result->amount?->amount() );
		self::assertSame( '4.3700' === $dollars ? '0.0000' : $dollars, $free->amount?->amount(), '100 dollars is over the limit of 1,000 cedis' );
		self::assertSame( [ [ 'from' => '20.0000', 'amount' => '13.1100' ] ], $result->price_rules?->weight_steps );
	}

	/** @return array<string, array{string, string, int, string}> */
	public static function heavy_goods_for_a_dollar_shopper(): array {
		return [
			'light'                             => [ '5', 'fixed_per_shipment', 1, '4.3700' ],
			'heavy, 150 cedis'                  => [ '25', 'fixed_per_shipment', 1, '13.1100' ],
			'heavy together'                    => [ '10', 'fixed_per_shipment', 2, '13.1100' ],
			'three heavy pieces, per item, 450' => [ '25', 'fixed_per_item', 3, '39.3400' ],
		];
	}

	public function test_the_switcher_gets_its_own_currency_and_the_shopper_the_exact_price(): void {
		$this->shopper_pays_in( 'GHS', 11.4376850128174 );
		$handed_over = ConvertedShippingRates::hand_over( 'a', '50.0000' );

		self::assertSame( '4.3700', $handed_over );
		self::assertSame( 50.0, $this->restored( 'a', round( 4.37 * 11.4376850128174, 2 ) ) );
	}

	public function test_only_a_price_in_another_currency_adds_a_step_to_the_shipping_rates(): void {
		$GLOBALS['cetech_de_test_filters'] = [];
		$this->shopper_pays_in( 'USD' );
		ConvertedShippingRates::hand_over( 'a', '4.3700' );

		self::assertArrayNotHasKey( 'woocommerce_package_rates', $GLOBALS['cetech_de_test_filters'] );

		$this->shopper_pays_in( 'GHS' );
		ConvertedShippingRates::hand_over( 'a', '50.0000' );

		self::assertArrayHasKey( 'woocommerce_package_rates', $GLOBALS['cetech_de_test_filters'] );
	}

	public function test_a_discount_by_another_plugin_stays(): void {
		$this->shopper_pays_in( 'GHS' );
		ConvertedShippingRates::hand_over( 'a', '50.0000' );

		self::assertSame( 45.0, $this->restored( 'a', 45.0 ) );
		self::assertSame( 12.0, $this->restored( 'of another method', 12.0 ) );
	}

	public function test_the_switchers_own_rounding_is_not_a_discount(): void {
		$this->shopper_pays_in( 'GHS', 11.4376850128174, true, 54.99 );
		ConvertedShippingRates::hand_over( 'a', '50.0000' );

		self::assertSame( 50.0, $this->restored( 'a', 54.99 ) );
		self::assertSame( 45.0, $this->restored( 'a', 45.0 ) );
	}

	/** The shop's own currency is another one here, and nothing tells which plugin changed it. */
	public function test_an_unknown_switcher_never_changes_a_price_in_the_shoppers_currency(): void {
		$saved = $GLOBALS['cetech_de_test_options'] ?? null;
		$GLOBALS['cetech_de_test_options']['woocommerce_currency'] = 'XXX';
		ConvertedShippingRates::hand_over( 'a', '4.3700' );

		try {
			self::assertSame( 4.37, $this->restored( 'a', 49.98 ) );
			self::assertSame( 4.37, $this->restored( 'a', 0.38 ) );
			self::assertSame( 0.0, $this->restored( 'a', 0.0 ), 'made free by another plugin' );
		} finally {
			$GLOBALS['cetech_de_test_options'] = $saved;
		}
	}

	public function test_a_switcher_that_leaves_shipping_alone_is_not_compensated(): void {
		$this->shopper_pays_in( 'GHS', 10.0, false );

		self::assertSame( '50.0000', ConvertedShippingRates::hand_over( 'a', '50.0000' ) );
	}

	public function test_saved_rates_are_dropped_when_the_currency_or_its_rate_changes(): void {
		$this->shopper_pays_in( 'GHS', 10.0 );
		$first = ShopCurrency::fingerprint();
		$this->shopper_pays_in( 'USD', 10.0 );
		$second = ShopCurrency::fingerprint();
		$this->shopper_pays_in( 'GHS', 11.0 );

		self::assertCount( 3, array_unique( [ $first, $second, ShopCurrency::fingerprint() ] ) );
	}

	private function shopper_pays_in( string $currency, float $cedis_for_a_dollar = 10.0, bool $converts_shipping = true, ?float $own_result = null ): void {
		ShopCurrency::use_switcher(
			new class( $currency, $cedis_for_a_dollar, $converts_shipping, $own_result ) implements CurrencySwitcher {
				public function __construct( private string $currency, private float $rate, private bool $converts_shipping, private ?float $own_result ) {
				}

				public function cart_currency(): string {
					return $this->currency;
				}

				public function base_currency(): string {
					return 'USD';
				}

				public function rates(): array {
					return [ 'USD' => 1.0, 'GHS' => $this->rate ];
				}

				public function converts_shipping_rates(): bool {
					return $this->converts_shipping;
				}

				public function converted_shipping_cost( float $cost ): ?float {
					return $this->own_result;
				}

				public function connect(): void {
				}
			}
		);
	}

	private function restored( string $rate_id, float $cost ): float {
		$rate = new class( $rate_id, $cost ) {
			public function __construct( private string $id, private float $cost ) {
			}

			public function get_id(): string {
				return $this->id;
			}

			public function get_cost(): float {
				return $this->cost;
			}

			public function set_cost( mixed $cost ): void {
				$this->cost = (float) $cost;
			}

			public function get_taxes(): array {
				return [];
			}
		};
		ConvertedShippingRates::restore( [ $rate_id => $rate ] );

		return $rate->get_cost();
	}

	/** @param array<string, string> $rules */
	private function quote( string $currency, ?string $order_amount = null, array $rules = [], ?array $cards = null, int $quantity = 1, ?int $product_id = null ): RateQuoteResult {
		return ( new RateQuoteEngine( new InMemoryQuoteRateCardRepository( $cards ?? [ [ PriceRules::KEY => $rules ] + $this->card( 'GHS', '50' ) ] ) ) )->quote(
			new RateQuoteRequest(
				2,
				3,
				$quantity,
				new CurrencyCode( $currency ),
				$product_id,
				price_rules: PriceRuleContext::for_order( $order_amount, new \DateTimeImmutable( '2027-01-15 10:00:00', new \DateTimeZone( 'UTC' ) ) )
			)
		);
	}

	/** @return array<string, mixed> */
	private function card( string $currency, string $amount ): array {
		return [
			'id'                  => 1,
			'internal_code'       => 'standard',
			'delivery_offer_id'   => 2,
			'destination_zone_id' => 3,
			'charge_type'         => 'fixed_per_shipment',
			'base_amount'         => $amount,
			'base_currency'       => $currency,
			'status'              => 'active',
		];
	}
}
