<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PriceRules;

use CetechDeliveryEngine\Application\RateQuote\OrderGoodsAmount;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleCartState;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleContext;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteResult;
use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Domain\RateCard\PriceRuleSource;
use CetechDeliveryEngine\Domain\ValueObject\CurrencyCode;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryQuoteRateCardRepository;
use PHPUnit\Framework\TestCase;

/** Free delivery from an amount, order-by time and minimum order, checked at their exact limits. */
final class PriceRulesTest extends TestCase {

	private mixed $previous_wc;

	protected function setUp(): void {
		$this->previous_wc = $GLOBALS['cetech_de_test_wc'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['cetech_de_test_wc'] = $this->previous_wc;
		unset( $GLOBALS['cetech_de_test_options']['woocommerce_tax_display_cart'] );
	}

	/** @dataProvider amounts_around_the_free_limit */
	public function test_free_delivery_starts_at_exactly_the_amount( ?string $order_amount, string $price ): void {
		self::assertSame( $price, $this->price( [ 'free_from_amount' => '10000' ], $order_amount ) );
	}

	/** @return array<string, array{?string, string}> */
	public static function amounts_around_the_free_limit(): array {
		return [
			'one pesewa below' => [ '9999.99', '80.0000' ],
			'exactly'          => [ '10000.00', '0.0000' ],
			'one pesewa above' => [ '10000.01', '0.0000' ],
			'empty order'      => [ '0', '80.0000' ],
			'unknown amount'   => [ null, '80.0000' ],
		];
	}

	/** @dataProvider times_around_the_order_by_time */
	public function test_an_option_closes_at_exactly_the_order_by_time( string $time, bool $open ): void {
		$result = $this->quote( [ 'order_by_time' => '15:00' ], '100', $time );

		self::assertSame( $open, $result->success );
		self::assertSame( $open ? null : RateQuoteEngine::ERROR_ORDER_BY_PASSED, $result->error_code );
		self::assertSame( '15:00', $result->price_rules?->order_by_time );
	}

	/** @return array<string, array{string, bool}> */
	public static function times_around_the_order_by_time(): array {
		return [
			'start of day'      => [ '00:00:00', true ],
			'one second before' => [ '14:59:59', true ],
			'exactly'           => [ '15:00:00', false ],
			'end of day'        => [ '23:59:59', false ],
		];
	}

	/** @dataProvider times_around_the_order_by_time */
	public function test_an_option_the_customer_has_chosen_stays_open_at_every_hour( string $time, bool $open ): void {
		$at     = new \DateTimeImmutable( '2027-01-15 ' . $time, new \DateTimeZone( 'UTC' ) );
		$rules  = [ 'order_by_time' => '15:00', 'same_day_only' => '1', 'free_from_amount' => '500', 'free_until_time' => '13:00' ];
		$result = $this->engine( $rules, 'fixed_per_shipment', static fn (): bool => $open )->quote( $this->request( PriceRuleContext::for_order( '600', $at )->with_closed_options() ) );

		self::assertTrue( $result->success );
		self::assertSame( $open ? null : RateQuoteEngine::ERROR_ORDER_BY_PASSED, $result->closed_today );
		self::assertSame( $time < '13:00' ? '0.0000' : '80.0000', $result->amount?->amount() );
	}

	public function test_a_closed_day_keeps_a_chosen_option_but_a_small_order_still_does_not(): void {
		$engine  = $this->engine( [ 'same_day_only' => '1', 'minimum_amount' => '200' ], 'fixed_per_shipment', static fn (): bool => false );
		$context = static fn ( string $amount ): PriceRuleContext => PriceRuleContext::for_order( $amount )->with_closed_options();

		self::assertSame( RateQuoteEngine::ERROR_NOT_SAME_DAY, $engine->quote( $this->request( $context( '200' ) ) )->closed_today );
		self::assertSame( RateQuoteEngine::ERROR_BELOW_MINIMUM_ORDER, $engine->quote( $this->request( $context( '199' ) ) )->error_code );
	}

	public function test_the_order_by_time_is_found_for_an_area_and_through_a_wider_one(): void {
		$at     = static fn ( string $time ): \DateTimeImmutable => new \DateTimeImmutable( '2027-01-15 ' . $time, new \DateTimeZone( 'UTC' ) );
		$engine = $this->engine( [ 'order_by_time' => '15:00' ] );

		foreach ( [ 3, 99, null ] as $area ) {
			self::assertFalse( $engine->order_by_has_passed( 2, $area, $at( '14:59' ) ) );
			self::assertTrue( $engine->order_by_has_passed( 2, $area, $at( '15:00' ) ) );
		}
		self::assertFalse( $engine->order_by_has_passed( 7, null, $at( '15:00' ) ), 'another option' );
		self::assertFalse( $this->engine( [ 'order_by_time' => '15:00', 'late_amount' => '90' ] )->order_by_has_passed( 2, null, $at( '15:00' ) ) );
	}

	public function test_an_option_can_change_its_price_instead_of_closing(): void {
		$rules = [ 'order_by_time' => '15:00', 'late_amount' => '120' ];

		self::assertSame( '80.0000', $this->price( $rules, '100', '14:59:59' ) );
		self::assertSame( '120.0000', $this->price( $rules, '100', '15:00:00' ) );
	}

	public function test_a_late_price_of_zero_is_free_and_not_hidden(): void {
		self::assertSame( '0.0000', $this->price( [ 'order_by_time' => '15:00', 'late_amount' => '0' ], '100', '15:00:00' ) );
	}

	public function test_free_delivery_can_end_earlier_than_the_option(): void {
		$rules = [ 'free_from_amount' => '10000', 'free_until_time' => '13:00', 'order_by_time' => '15:00' ];

		self::assertSame( '0.0000', $this->price( $rules, '10000', '12:59:59' ) );
		self::assertSame( '80.0000', $this->price( $rules, '10000', '13:00:00' ) );
		self::assertSame( RateQuoteEngine::ERROR_ORDER_BY_PASSED, $this->quote( $rules, '10000', '15:00:00' )->error_code );
	}

	public function test_the_minimum_order_counts_from_exactly_the_amount(): void {
		$rules = [ 'minimum_amount' => '200' ];

		self::assertSame( RateQuoteEngine::ERROR_BELOW_MINIMUM_ORDER, $this->quote( $rules, '199.99' )->error_code );
		self::assertSame( '80.0000', $this->price( $rules, '200.00' ) );
	}

	public function test_a_product_page_keeps_the_price_below_the_minimum(): void {
		$result = $this->engine( [ 'minimum_amount' => '200' ] )->quote( $this->request( PriceRuleContext::while_shopping( '150' ) ) );

		self::assertSame( '80.0000', $result->amount?->amount() );
		self::assertTrue( $result->price_rules?->is_below_minimum( '150' ) );
	}

	/** @dataProvider arrivals */
	public function test_a_same_day_charge_closes_when_an_order_cannot_arrive_today( ?bool $arrives, bool $open ): void {
		$asked   = [];
		$arrival = static function ( RateQuoteRequest $request, \DateTimeImmutable $at ) use ( $arrives, &$asked ): ?bool {
			$asked[] = $request->delivery_offer_id . ' ' . $at->format( 'Y-m-d H:i' );
			return $arrives;
		};
		$at      = new \DateTimeImmutable( '2027-01-17 10:00', new \DateTimeZone( 'UTC' ) );
		$quote   = fn ( array $rules, PriceRuleContext $context ): RateQuoteResult => $this->engine( $rules, 'fixed_per_shipment', $arrival )->quote( $this->request( $context ) );

		$result = $quote( [ 'same_day_only' => '1' ], PriceRuleContext::for_order( '100', $at ) );
		self::assertSame( $open ? null : RateQuoteEngine::ERROR_NOT_SAME_DAY, $result->error_code );
		self::assertSame( [ '2 2027-01-17 10:00' ], $asked );

		self::assertTrue( $quote( [ 'same_day_only' => '1' ], PriceRuleContext::on_any_day( '100', $at ) )->success );
		self::assertTrue( $quote( [ 'same_day_only' => '1' ], PriceRuleContext::ignored() )->success );
		self::assertTrue( $quote( [ 'free_from_amount' => '500' ], PriceRuleContext::for_order( '100', $at ) )->success );
		self::assertCount( 1, $asked, 'other charges never ask for a date' );
	}

	/** @return array<string, array{?bool, bool}> */
	public static function arrivals(): array {
		return [
			'today'            => [ true, true ],
			'a later day'      => [ false, false ],
			'no date is known' => [ null, true ],
		];
	}

	public function test_a_place_check_ignores_the_rules(): void {
		$engine = $this->engine( [ 'order_by_time' => '00:01', 'minimum_amount' => '200' ] );

		self::assertTrue( $engine->quote( $this->request( PriceRuleContext::ignored() ) )->success );
	}

	public function test_rules_that_cannot_be_read_never_give_the_plain_price(): void {
		foreach ( [ false, 'not json', [ 'order_by_time' => '25:00' ] ] as $damaged ) {
			self::assertSame( RateQuoteEngine::ERROR_INVALID_PRICE_RULES, $this->quote( $damaged, '100' )->error_code );
		}
	}

	public function test_a_per_item_charge_becomes_free_as_a_whole(): void {
		$engine  = $this->engine( [ 'free_from_amount' => '500' ], 'fixed_per_item' );
		$context = static fn ( string $amount ): PriceRuleContext => PriceRuleContext::for_order( $amount );

		self::assertSame( '240.0000', $engine->quote( $this->request( $context( '499.99' ), 3 ) )->amount?->amount() );
		self::assertSame( '0.0000', $engine->quote( $this->request( $context( '500' ), 3 ) )->amount?->amount() );
	}

	/** @dataProvider wrong_settings */
	public function test_wrong_settings_are_refused( array $rules ): void {
		$this->expectException( \InvalidArgumentException::class );
		PriceRules::from_array( $rules );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function wrong_settings(): array {
		return [
			'free from nothing'          => [ [ 'free_from_amount' => '0' ] ],
			'negative amount'            => [ [ 'minimum_amount' => '-5' ] ],
			'words'                      => [ [ 'minimum_amount' => 'many' ] ],
			'comma'                      => [ [ 'free_from_amount' => '10,000' ] ],
			'time of midnight'           => [ [ 'order_by_time' => '00:00' ] ],
			'impossible time'            => [ [ 'order_by_time' => '24:00' ] ],
			'free time without amount'   => [ [ 'free_until_time' => '13:00' ] ],
			'late fee without a time'    => [ [ 'late_amount' => '50' ] ],
			'same day as a word'         => [ [ 'same_day_only' => 'yes' ] ],
			'list in place of an amount' => [ [ 'minimum_amount' => [ '5' ] ] ],
		];
	}

	public function test_blank_settings_mean_no_rules(): void {
		self::assertTrue( PriceRules::from_array( [ 'free_from_amount' => ' ', 'order_by_time' => '', 'late_amount' => null, 'same_day_only' => '' ] )->is_empty() );
		self::assertTrue( PriceRules::from_row( [ 'id' => 1 ] )->is_empty() );
	}

	public function test_the_order_amount_is_all_goods_after_discounts(): void {
		$this->cart( [ [ 'line_subtotal' => 9000, 'line_total' => 8000, 'line_tax' => 400 ], [ 'line_total' => 1999.99, 'line_tax' => 0 ] ] );
		self::assertSame( '9999.99', OrderGoodsAmount::in_cart() );

		$GLOBALS['cetech_de_test_options']['woocommerce_tax_display_cart'] = 'incl';
		self::assertSame( '10399.99', OrderGoodsAmount::in_cart() );
	}

	public function test_the_cart_state_moves_when_the_amount_or_the_time_does(): void {
		$this->cart( [ [ 'line_total' => 100 ] ] );
		$started = $_SERVER['REQUEST_TIME'];
		$source  = new class() implements PriceRuleSource {
			/** @var array<int, array<string, string>|false> */
			public array $rules = [];

			public function all(): array {
				return $this->rules;
			}

			public function clear(): void {
			}
		};
		$state = new PriceRuleCartState( $source );
		self::assertNull( $state->package_state() );

		$source->rules = [ 1 => [ 'order_by_time' => '15:00' ], 2 => [ 'free_from_amount' => '10', 'free_until_time' => '13:00' ], 3 => false ];
		try {
			foreach ( [ '12:59:59' => 0, '13:00:00' => 1, '14:59:59' => 1, '15:00:00' => 2 ] as $time => $passed ) {
				$_SERVER['REQUEST_TIME'] = strtotime( '2027-01-15 ' . $time . ' UTC' );
				self::assertSame( [ 'order_amount' => '100.00', 'times_passed' => $passed ], $state->package_state(), $time );
			}

			$source->rules = [ 1 => [ 'same_day_only' => '1' ] ];
			self::assertSame( [ 'order_amount' => '100.00', 'times_passed' => 0, 'day' => '2027-01-15' ], $state->package_state(), 'rates of yesterday are not reused' );
		} finally {
			$_SERVER['REQUEST_TIME'] = $started;
		}
	}

	/** @param list<array<string, mixed>> $lines */
	private function cart( array $lines ): void {
		$GLOBALS['cetech_de_test_wc'] = (object) [
			'cart' => new class( $lines ) {
				/** @param list<array<string, mixed>> $lines */
				public function __construct( private array $lines ) {
				}

				/** @return list<array<string, mixed>> */
				public function get_cart(): array {
					return $this->lines;
				}
			},
		];
	}

	private function price( mixed $rules, ?string $order_amount, string $time = '10:00:00' ): ?string {
		return $this->quote( $rules, $order_amount, $time )->amount?->amount();
	}

	private function quote( mixed $rules, ?string $order_amount, string $time = '10:00:00' ): RateQuoteResult {
		return $this->engine( $rules )->quote(
			$this->request( PriceRuleContext::for_order( $order_amount, new \DateTimeImmutable( '2027-01-15 ' . $time, new \DateTimeZone( 'UTC' ) ) ) )
		);
	}

	private function engine( mixed $rules, string $charge_type = 'fixed_per_shipment', ?\Closure $arrives_same_day = null ): RateQuoteEngine {
		return new RateQuoteEngine(
			new InMemoryQuoteRateCardRepository(
				[
					[
						'id'                  => 1,
						'internal_code'       => 'same-day',
						'delivery_offer_id'   => 2,
						'destination_zone_id' => 3,
						'charge_type'         => $charge_type,
						'base_amount'         => '80',
						'base_currency'       => 'GHS',
						'status'              => 'active',
						PriceRules::KEY       => $rules,
					],
				]
			),
			$arrives_same_day
		);
	}

	private function request( PriceRuleContext $context, int $quantity = 1 ): RateQuoteRequest {
		return new RateQuoteRequest( 2, 3, $quantity, new CurrencyCode( 'GHS' ), price_rules: $context );
	}
}
