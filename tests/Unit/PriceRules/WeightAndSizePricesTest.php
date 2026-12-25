<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PriceRules;

use CetechDeliveryEngine\Application\RateQuote\ParcelContents;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleCartState;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleContext;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;
use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Domain\RateCard\PriceRuleSource;
use CetechDeliveryEngine\Domain\ValueObject\CurrencyCode;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryQuoteRateCardRepository;
use PHPUnit\Framework\TestCase;

/** Prices from a weight or a length, alone and together with the other rules. The plain fee is 50. */
final class WeightAndSizePricesTest extends TestCase {

	private const LIGHT = 1;

	private const HEAVY = 2;

	private const LONG = 3;

	private const UNKNOWN = 4;

	private const STEPS = [
		'weight_steps' => [ [ 'from' => '20', 'amount' => '150' ], [ 'from' => '50', 'amount' => '300' ] ],
		'weight_unit'  => 'kg',
		'size_steps'   => [ [ 'from' => '200', 'amount' => '180' ] ],
		'size_unit'    => 'cm',
	];

	/** @var array<string, mixed> */
	private array $saved = [];

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/stubs/woocommerce-product-stub.php';
		foreach ( [ 'cetech_de_test_wc', 'cetech_de_test_wc_products', 'cetech_de_test_options' ] as $key ) {
			$this->saved[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$GLOBALS['cetech_de_test_options']['woocommerce_weight_unit']    = 'kg';
		$GLOBALS['cetech_de_test_options']['woocommerce_dimension_unit'] = 'cm';
		$GLOBALS['cetech_de_test_wc_products']                           = [
			self::LIGHT   => $this->product( '10', '30', '', '' ),
			self::HEAVY   => $this->product( '45.5', '80', '60', '40' ),
			self::LONG    => $this->product( '4', '20', '250', '5' ),
			self::UNKNOWN => $this->product( '', '', '', '' ),
		];
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
	}

	public function test_a_heavy_and_a_long_product_show_their_own_price(): void {
		self::assertSame( '50.0000', $this->price( [ self::LIGHT => 1 ] ) );
		self::assertSame( '150.0000', $this->price( [ self::HEAVY => 1 ] ) );
		self::assertSame( '180.0000', $this->price( [ self::LONG => 1 ] ) );
	}

	public function test_without_steps_a_heavy_product_costs_what_it_did(): void {
		self::assertSame( '50.0000', $this->price( [ self::HEAVY => 9, self::LONG => 1 ], [] ) );
	}

	public function test_quantity_and_other_products_count_from_exactly_the_weight(): void {
		self::assertSame( '150.0000', $this->price( [ self::LIGHT => 2 ] ), '20 kg' );
		$GLOBALS['cetech_de_test_wc_products'][ self::LIGHT ] = $this->product( '9.999', '', '', '' );
		self::assertSame( '50.0000', $this->price( [ self::LIGHT => 2 ] ), '19.998 kg' );
		$GLOBALS['cetech_de_test_wc_products'][ self::LIGHT ] = $this->product( '0.1', '', '', '' );
		self::assertSame( '150.0000', $this->price( [ self::LIGHT => 200 ] ), '200 times 0.1 kg' );
		self::assertSame( '300.0000', $this->price( [ self::HEAVY => 1, self::LONG => 2 ] ), '53.5 kg' );
	}

	public function test_nothing_is_too_heavy_for_the_last_row(): void {
		self::assertSame( '300.0000', $this->price( [ self::HEAVY => 100 ] ) );
	}

	public function test_a_product_without_weight_or_size_pays_the_fee_and_hides_nothing(): void {
		self::assertSame( '50.0000', $this->price( [ self::UNKNOWN => 50 ] ) );
		self::assertSame( '50.0000', $this->price( [ 999 => 1 ] ) );
		self::assertSame( '150.0000', $this->price( [ self::UNKNOWN => 1, self::HEAVY => 1 ] ) );
	}

	public function test_a_charge_per_item_looks_at_each_piece(): void {
		self::assertSame( '100.0000', $this->price( [ self::LIGHT => 2 ], self::STEPS, 'fixed_per_item' ) );
		self::assertSame( '400.0000', $this->price( [ self::LIGHT => 2, self::HEAVY => 2 ], self::STEPS, 'fixed_per_item' ) );
	}

	public function test_the_price_of_one_product_needs_no_list(): void {
		$request = new RateQuoteRequest( 2, 3, 2, new CurrencyCode( 'GHS' ), 7, self::HEAVY );

		self::assertSame( '300.0000', $this->engine( self::STEPS )->quote( $request )->amount?->amount(), 'two pieces of the variation, 91 kg' );
	}

	public function test_units_of_the_shop_and_of_the_charge_may_differ(): void {
		$GLOBALS['cetech_de_test_options']['woocommerce_weight_unit']    = 'lbs';
		$GLOBALS['cetech_de_test_options']['woocommerce_dimension_unit'] = 'in';

		self::assertSame( '50.0000', $this->price( [ self::LIGHT => 4 ] ), '40 lbs is 18.1 kg, and 30 in is 76 cm' );
		self::assertSame( '150.0000', $this->price( [ self::LIGHT => 5 ] ), '50 lbs is 22.7 kg' );
		self::assertSame( '180.0000', $this->price( [ self::HEAVY => 1 ] ), '45.5 lbs is 20.6 kg, and 80 in is 203 cm' );
	}

	public function test_free_delivery_covers_heavy_goods_unless_staff_say_otherwise(): void {
		$free = [ 'free_from_amount' => '10000' ] + self::STEPS;

		self::assertSame( '0.0000', $this->price( [ self::HEAVY => 1 ], $free, order_amount: '10000' ) );
		self::assertSame( '150.0000', $this->price( [ self::HEAVY => 1 ], $free, order_amount: '9999.99' ) );
		self::assertSame( '150.0000', $this->price( [ self::HEAVY => 1 ], [ 'steps_when_free' => '1' ] + $free, order_amount: '10000' ) );
		self::assertSame( '0.0000', $this->price( [ self::LIGHT => 1 ], [ 'steps_when_free' => '1' ] + $free, order_amount: '10000' ) );
	}

	public function test_after_the_order_by_time_the_higher_fee_is_charged(): void {
		$rules = [ 'order_by_time' => '15:00', 'late_amount' => '160' ] + self::STEPS;

		self::assertSame( '150.0000', $this->price( [ self::HEAVY => 1 ], $rules, time: '14:59' ) );
		self::assertSame( '160.0000', $this->price( [ self::HEAVY => 1 ], $rules, time: '15:00' ) );
		self::assertSame( '180.0000', $this->price( [ self::LONG => 1 ], $rules, time: '15:00' ) );
	}

	public function test_the_minimum_order_still_closes_the_option(): void {
		$result = $this->engine( [ 'minimum_amount' => '200' ] + self::STEPS )->quote( $this->request( [ self::HEAVY => 1 ], '199.99', '10:00' ) );

		self::assertSame( RateQuoteEngine::ERROR_BELOW_MINIMUM_ORDER, $result->error_code );
	}

	public function test_saved_steps_are_sorted_and_come_back_the_same(): void {
		$rules = PriceRules::from_array( [ 'weight_steps' => [ [ 'from' => '50', 'amount' => '300' ], [ 'from' => '', 'amount' => '' ], [ 'from' => '20', 'amount' => '150' ] ], 'weight_unit' => 'kg', 'size_steps' => [], 'size_unit' => 'cm' ] )->to_array();

		self::assertSame( [ 'weight_steps' => [ [ 'from' => '20.0000', 'amount' => '150.0000' ], [ 'from' => '50.0000', 'amount' => '300.0000' ] ], 'weight_unit' => 'kg' ], $rules );
		self::assertSame( $rules, PriceRules::from_row( [ PriceRules::KEY => json_encode( $rules ) ] )->to_array() );
	}

	/** @dataProvider wrong_steps */
	public function test_wrong_steps_are_refused( array $rules ): void {
		$this->expectException( \InvalidArgumentException::class );
		PriceRules::from_array( $rules );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function wrong_steps(): array {
		$row = static fn ( mixed $from, mixed $amount ): array => [ 'from' => $from, 'amount' => $amount ];

		return [
			'no price'          => [ [ 'weight_steps' => [ $row( '20', '' ) ], 'weight_unit' => 'kg' ] ],
			'no weight'         => [ [ 'weight_steps' => [ $row( '', '150' ) ], 'weight_unit' => 'kg' ] ],
			'from nothing'      => [ [ 'weight_steps' => [ $row( '0', '150' ) ], 'weight_unit' => 'kg' ] ],
			'same start twice'  => [ [ 'weight_steps' => [ $row( '20', '150' ), $row( '20.0', '160' ) ], 'weight_unit' => 'kg' ] ],
			'heavier is less'   => [ [ 'weight_steps' => [ $row( '20', '150' ), $row( '50', '140' ) ], 'weight_unit' => 'kg' ] ],
			'unknown unit'      => [ [ 'weight_steps' => [ $row( '20', '150' ) ], 'weight_unit' => 'stone' ] ],
			'no unit'           => [ [ 'size_steps' => [ $row( '200', '150' ) ] ] ],
			'text for a list'   => [ [ 'size_steps' => 'many', 'size_unit' => 'cm' ] ],
			'text for a row'    => [ [ 'size_steps' => [ 'many' ], 'size_unit' => 'cm' ] ],
			'free without free' => [ [ 'steps_when_free' => '1' ] + self::STEPS ],
			'free without step' => [ [ 'steps_when_free' => '1', 'free_from_amount' => '10' ] ],
		];
	}

	public function test_the_cart_state_moves_when_staff_change_a_weight(): void {
		$GLOBALS['cetech_de_test_wc'] = (object) [
			'cart' => new class() {
				/** @return list<array<string, mixed>> */
				public function get_cart(): array {
					return [ [ 'product_id' => 2, 'quantity' => 1, 'line_total' => 100 ] ];
				}
			},
		];
		$source = new class( self::STEPS ) implements PriceRuleSource {
			/** @param array<string, mixed> $rules */
			public function __construct( private array $rules ) {
			}

			public function all(): array {
				return [ 1 => $this->rules ];
			}

			public function clear(): void {
			}
		};
		$state  = new PriceRuleCartState( $source );
		$before = $state->package_state();
		self::assertSame( $before, $state->package_state() );

		$GLOBALS['cetech_de_test_wc_products'][ self::HEAVY ] = $this->product( '55', '80', '60', '40' );
		self::assertNotSame( $before, $state->package_state() );
	}

	/** @param array<int, int> $pieces Quantity by product ID. */
	private function price( array $pieces, array $rules = self::STEPS, string $charge_type = 'fixed_per_shipment', ?string $order_amount = '100', string $time = '10:00' ): ?string {
		return $this->engine( $rules, $charge_type )->quote( $this->request( $pieces, $order_amount, $time ) )->amount?->amount();
	}

	/** @param array<int, int> $pieces */
	private function request( array $pieces, ?string $order_amount, string $time ): RateQuoteRequest {
		$items = [];
		foreach ( $pieces as $id => $quantity ) {
			$items[] = [ 'product_id' => $id, 'quantity' => $quantity ];
		}

		return new RateQuoteRequest( 2, 3, array_sum( $pieces ), new CurrencyCode( 'GHS' ), price_rules: PriceRuleContext::for_order( $order_amount, new \DateTimeImmutable( '2027-01-15 ' . $time, new \DateTimeZone( 'UTC' ) ) ), contents: ParcelContents::of_cart_items( $items ) );
	}

	private function engine( array $rules, string $charge_type = 'fixed_per_shipment' ): RateQuoteEngine {
		return new RateQuoteEngine(
			new InMemoryQuoteRateCardRepository(
				[
					[
						'id'                  => 1,
						'internal_code'       => 'same-day',
						'delivery_offer_id'   => 2,
						'destination_zone_id' => 3,
						'charge_type'         => $charge_type,
						'base_amount'         => '50',
						'base_currency'       => 'GHS',
						'status'              => 'active',
						PriceRules::KEY       => $rules,
					],
				]
			)
		);
	}

	private function product( string $weight, string $length, string $width, string $height ): \WC_Product {
		return new \WC_Product( [ 'weight' => $weight, 'length' => $length, 'width' => $width, 'height' => $height ] );
	}
}
