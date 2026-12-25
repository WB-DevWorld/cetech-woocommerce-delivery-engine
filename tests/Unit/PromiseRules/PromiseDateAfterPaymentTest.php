<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\Order\{OrderDeliveryLineSnapshot, PromiseDateAfterPayment, PromiseOrderFreezeSnapshot};
use CetechDeliveryEngine\Application\PromiseDates\{FrozenOrderPromiseReader, PaymentDateOptions, PromiseDateProvider, PromiseDateRangeFormatter, PromiseDateRequest, PromiseDisplay};
use PHPUnit\Framework\TestCase;

/** The promised date of an order that was paid too late for it. */
final class PromiseDateAfterPaymentTest extends TestCase {

	private const GROUP  = 'in_warehouse|delivery|1|d82e40d783c5fcdd';
	private const OTHER  = 'in_warehouse|delivery|2|d82e40d783c5fcdd';
	private const PLACED = '2027-01-08 16:50:00';

	protected function setUp(): void {
		$GLOBALS['cetech_de_test_options'] = [ PaymentDateOptions::OPTION => [ 6 ] ];
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_options'], $GLOBALS['cetech_de_test_wc_orders'] );
	}

	/** Option 6 arrives the next day, or a day later from 5:00 pm. Option 5 does the same but is not ticked. */
	private static function provider(): PromiseDateProvider {
		return new class() implements PromiseDateProvider {
			public function promise_for( PromiseDateRequest $request ): ?PromiseDisplay {
				$day = $request->at->modify( $request->at->format( 'H' ) >= '17' ? '+2 days' : '+1 day' )->format( 'Y-m-d' );

				return PromiseDisplay::window( $day, $day, 'Africa/Accra', 'promise:x:00000000-0000-4000-8000-000000000001' );
			}
		};
	}

	private static function line( string $group, int $offer ): OrderDeliveryLineSnapshot {
		return new OrderDeliveryLineSnapshot( contract_version: '1', snapshot_version: '1', product_id: 41, variation_id: null, fulfilment_availability: 'in_warehouse', fulfilment_choice: 'delivery', delivery_offer_id: $offer, delivery_offer_public_label: 'Next day', delivery_offer_public_description: null, estimate_text: null, rule_id: null, destination_zone_id: 5, quantity: 1, currency_code: 'GHS', quoted_amount: null, quote_status: 'quoted', rate_card_id: null, rate_card_code: null, snapshotted_at: self::PLACED, delivery_group_id: $group );
	}

	/** @param array<string, string> $promised Group => date. */
	private static function order( ?string $paid, array $promised = [ self::GROUP => '2027-01-09' ], string $method = 'bacs' ): \WC_Order {
		$utc    = new \DateTimeZone( 'UTC' );
		$groups = array_map( static fn ( string $day ): PromiseDisplay => PromiseDisplay::window( $day, $day, 'Africa/Accra', 'promise:x:00000000-0000-4000-8000-000000000001' ), $promised );
		$order  = new class( [
			'id'             => 77,
			'status'         => 'processing',
			'payment_method' => $method,
			'date_created'   => new \DateTimeImmutable( self::PLACED, $utc ),
			'date_paid'      => null === $paid ? null : new \DateTimeImmutable( $paid, $utc ),
			'meta'           => [ FrozenOrderPromiseReader::META_KEY => PromiseOrderFreezeSnapshot::encode( $groups, 'tz-1' ) ],
		] ) extends \WC_Order {
			/** @var list<array{0: string, 1: int}> */
			public array $notes = [];
			public function add_order_note( string $note, int $is_customer_note = 0 ): int {
				$this->notes[] = [ $note, $is_customer_note ];

				return count( $this->notes );
			}
		};
		$GLOBALS['cetech_de_test_wc_orders'] = [ 77 => $order ];

		return $order;
	}

	/** @param list<OrderDeliveryLineSnapshot>|null $lines */
	private static function subject( ?array $lines = null, bool $has_shipment = false ): PromiseDateAfterPayment {
		return new PromiseDateAfterPayment( new PaymentDateOptions(), self::provider(), new PromiseDateRangeFormatter(), static fn (): string => 'tz-1', static fn ( string $method ): bool => 'cod' === $method, static fn ( int $id ): bool => $has_shipment, static fn (): array => $lines ?? [ self::line( self::GROUP, 6 ) ] );
	}

	/** @return array<string, string> */
	private static function dates( \WC_Order $order ): array {
		return array_map( static fn ( PromiseDisplay $promise ): string => $promise->to_date, PromiseOrderFreezeSnapshot::decode( $order->get_meta( FrozenOrderPromiseReader::META_KEY ) )['groups'] );
	}

	public function test_a_payment_after_the_limit_moves_the_date_and_tells_the_customer_once(): void {
		$order = self::order( '2027-01-08 17:01:00' );
		self::assertTrue( self::subject()->paid( 77 ) );
		self::assertSame( [ self::GROUP => '2027-01-10' ], self::dates( $order ) );
		self::assertFalse( self::subject()->paid( 77 ), 'The same payment is not counted twice.' );
		self::assertCount( 1, $order->notes );
		self::assertSame( 1, $order->notes[0][1], 'The note goes to the customer.' );
		self::assertStringContainsString( 'Sat 9 Jan', $order->notes[0][0] );
		self::assertStringContainsString( 'Sun 10 Jan', $order->notes[0][0] );
	}

	public function test_a_payment_in_time_keeps_the_date(): void {
		$order = self::order( '2027-01-08 16:59:59' );
		self::assertFalse( self::subject()->paid( 77 ) );
		self::assertSame( [ self::GROUP => '2027-01-09' ], self::dates( $order ) );
		self::assertSame( [], $order->notes );
	}

	public function test_when_the_date_never_moves(): void {
		$late = '2027-01-08 17:01:00';
		self::order( null );
		self::assertFalse( self::subject()->paid( 77 ), 'Not paid.' );
		self::order( $late, method: 'cod' );
		self::assertFalse( self::subject()->paid( 77 ), 'Cash on delivery.' );
		self::order( $late );
		self::assertFalse( self::subject( has_shipment: true )->paid( 77 ), 'Already has a shipment.' );
		self::order( $late, [ self::GROUP => '2027-01-12' ] );
		self::assertFalse( self::subject()->paid( 77 ), 'A date never moves earlier.' );
		self::order( $late, [] );
		self::assertFalse( self::subject()->paid( 77 ), 'No date was promised.' );
		$GLOBALS['cetech_de_test_options'] = [];
		self::order( $late );
		self::assertFalse( self::subject()->paid( 77 ), 'Nothing is ticked.' );
	}

	public function test_a_change_of_the_rules_alone_moves_nothing(): void {
		// Today's rules give the 9th for both times; the order was promised the 8th under older ones.
		$order = self::order( '2027-01-08 16:55:00', [ self::GROUP => '2027-01-08' ] );
		self::assertFalse( self::subject()->paid( 77 ) );
		self::assertSame( [ self::GROUP => '2027-01-08' ], self::dates( $order ) );
	}

	public function test_only_groups_where_every_line_is_ticked_move(): void {
		$order = self::order( '2027-01-08 17:01:00', [ self::GROUP => '2027-01-09', self::OTHER => '2027-01-09' ] );
		self::assertTrue( self::subject( [ self::line( self::GROUP, 6 ), self::line( self::OTHER, 6 ), self::line( self::OTHER, 5 ) ] )->paid( 77 ) );
		self::assertSame( [ self::GROUP => '2027-01-10', self::OTHER => '2027-01-09' ], self::dates( $order ) );
	}

	public function test_a_failure_never_reaches_the_payment(): void {
		self::order( '2027-01-08 17:01:00' );
		$subject = new PromiseDateAfterPayment( new PaymentDateOptions(), self::provider(), new PromiseDateRangeFormatter(), static fn (): string => 'tz-1', static fn (): bool => throw new \RuntimeException( 'down' ), static fn (): bool => false );
		self::assertFalse( $subject->paid( 77 ) );
	}

	public function test_the_saved_choice_is_cleaned(): void {
		$options = new PaymentDateOptions();
		self::assertTrue( $options->save( [ 7, 6, 6, 0, -1 ] ) );
		self::assertSame( [ 6, 7 ], $options->ids() );
		self::assertFalse( $options->includes( null ) );
	}
}
