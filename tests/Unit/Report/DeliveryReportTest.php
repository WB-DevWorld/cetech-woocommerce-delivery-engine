<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Report;

use CetechDeliveryEngine\Application\Report\DeliveryReport;
use CetechDeliveryEngine\Application\Report\DeliveryReportService;
use CetechDeliveryEngine\Application\Report\DeliveryReportSource;
use CetechDeliveryEngine\Domain\Report\DeliveryTiming;
use CetechDeliveryEngine\Domain\Report\ReportPeriod;
use PHPUnit\Framework\TestCase;

/** The rules of the figures. The whole report against a hand count is DeliveryReportRealDatabaseTest. */
final class DeliveryReportTest extends TestCase {

	/** @param array<string, list<array<string, mixed>>> $stored */
	private function report( array $stored, int $limit = 100 ): DeliveryReport {
		$source  = new class( $stored ) implements DeliveryReportSource {
			/** @param array<string, list<array<string, mixed>>> $stored */
			public function __construct( private readonly array $stored ) {
			}

			public function orders( string $from, string $until, int $limit ): array {
				return array_slice( $this->stored['orders'] ?? [], 0, $limit );
			}

			public function choices( string $from, string $until ): array {
				return [];
			}

			public function fee_orders( string $from, string $until ): array {
				return $this->stored['fees'] ?? [];
			}

			public function refunds( string $from, string $until ): array {
				return $this->stored['refunds'] ?? [];
			}

			public function deliveries( string $from, string $until ): array {
				return [];
			}

			public function history( string $from, string $until ): array {
				return [];
			}
		};
		$period = ReportPeriod::between( '2026-12-01', '2026-12-31', new \DateTimeZone( 'Africa/Accra' ) );
		self::assertNotNull( $period );

		return ( new DeliveryReportService( $source, static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-12-25' ), $limit ) )->report( $period );
	}

	/** @return array<string, mixed> */
	private static function order( int $id, array $changes = [] ): array {
		return $changes + [ 'id' => $id, 'status' => 'completed', 'currency' => 'GHS', 'total' => '150.00', 'shipping' => '50.00', 'shipping_tax' => '7.50', 'paid' => 1, 'created' => '2026-12-05 10:00:00', 'fee_status' => null, 'promise' => null ];
	}

	/** @return array<string, mixed> */
	private static function refund( int $order, string $total, string $shipping = '0', string $tax = '0', int $named = 1 ): array {
		return [ 'order_id' => $order, 'total' => $total, 'shipping' => $shipping, 'shipping_tax' => $tax, 'named' => $named ];
	}

	/** @return iterable<string, array{0: DeliveryTiming, 1: bool, 2: bool, 3: string|null, 4: string|null}> */
	public static function timings(): iterable {
		yield 'on the promised day'        => [ DeliveryTiming::OnTime, true, false, '2026-12-20', '2026-12-20' ];
		yield 'the day after'              => [ DeliveryTiming::Late, true, false, '2026-12-20', '2026-12-21' ];
		yield 'not there, day over'        => [ DeliveryTiming::Overdue, false, false, '2026-12-24', null ];
		yield 'not there, day is today'    => [ DeliveryTiming::NotDue, false, false, '2026-12-25', null ];
		yield 'nothing promised'           => [ DeliveryTiming::NoDay, true, false, null, '2026-12-21' ];
		yield 'delivered, nobody knows when' => [ DeliveryTiming::DayUnknown, true, false, '2026-12-20', null ];
		yield 'cancelled'                  => [ DeliveryTiming::Cancelled, false, true, '2026-12-20', null ];
	}

	/** @dataProvider timings */
	public function test_what_makes_a_delivery_late( DeliveryTiming $expected, bool $delivered, bool $cancelled, ?string $promised, ?string $day ): void {
		self::assertSame( $expected, DeliveryTiming::of( $delivered, $cancelled, $promised, $day, '2026-12-25' ) );
	}

	public function test_a_period_is_whole_days_of_the_shop(): void {
		$zone   = new \DateTimeZone( 'Africa/Nairobi' );
		$period = ReportPeriod::between( '2026-12-01', '2026-12-31', $zone );
		self::assertSame( [ '2026-11-30 21:00:00', '2026-12-31 21:00:00' ], [ $period?->starts_utc(), $period?->ends_utc() ] );
		self::assertSame( [ '2026-12-02', null, null ], [ $period?->day_of( '2026-12-01 21:00:00' ), $period?->day_of( null ), $period?->day_of( '0000-00-00 00:00:00' ) ] );

		foreach ( [ [ '2026-12-02', '2026-12-01' ], [ '2026-02-30', '2026-03-01' ], [ '', '2026-03-01' ], [ '2025-01-01', '2026-12-31' ] ] as [ $from, $to ] ) {
			self::assertNull( ReportPeriod::between( $from, $to, $zone ), "{$from} to {$to}" );
		}
		self::assertNotNull( ReportPeriod::between( '2028-01-01', '2028-12-31', $zone ), 'A leap year fits.' );

		$last = ReportPeriod::choices( new \DateTimeImmutable( '2027-03-31', $zone ) )['last_month'];
		self::assertSame( [ '2027-02-01', '2027-02-28' ], [ $last->from, $last->to ] );
	}

	/** @return iterable<string, array{0: string, 1: string, 2: string, 3: string}> */
	public static function periods_before(): iterable {
		yield 'a whole month'             => [ '2026-12-01', '2026-12-31', '2026-11-01', '2026-11-30' ];
		yield 'a whole short month'       => [ '2027-02-01', '2027-02-28', '2027-01-01', '2027-01-31' ];
		yield 'this month so far'         => [ '2026-12-01', '2026-12-26', '2026-11-01', '2026-11-26' ];
		yield 'more days than the month before' => [ '2027-03-01', '2027-03-30', '2027-02-01', '2027-02-28' ];
		yield 'January'                   => [ '2027-01-01', '2027-01-31', '2026-12-01', '2026-12-31' ];
		yield 'this year so far'          => [ '2026-01-01', '2026-12-26', '2025-01-01', '2025-12-26' ];
		yield 'a leap day'                => [ '2028-01-01', '2028-02-29', '2027-01-01', '2027-02-28' ];
		yield 'seven days'                => [ '2026-12-20', '2026-12-26', '2026-12-13', '2026-12-19' ];
		yield 'one day'                   => [ '2026-03-05', '2026-03-05', '2026-03-04', '2026-03-04' ];
	}

	/** @dataProvider periods_before */
	public function test_a_period_is_compared_with_the_one_before( string $from, string $to, string $before_from, string $before_to ): void {
		$before = ReportPeriod::between( $from, $to, new \DateTimeZone( 'UTC' ) )?->before();

		self::assertSame( [ $before_from, $before_to ], [ $before?->from, $before?->to ] );
	}

	public function test_a_refund_of_everything_gives_the_delivery_money_back_once(): void {
		$report = $this->report( [ 'orders' => [ self::order( 1 ) ], 'refunds' => [ self::refund( 1, '-57.50', '-50', '-7.5' ), self::refund( 1, '-92.50', named: 0 ) ] ] );
		$money  = $report->money['GHS'];
		self::assertSame( [ 50.0, 7.5, 0.0, 0.0, 0.0 ], [ $money->given_back, $money->given_back_tax, $money->income(), $money->income_tax(), $money->unclear_refunds ] );
	}

	public function test_a_part_refund_of_the_delivery_lowers_the_income_or_what_is_still_to_be_paid(): void {
		$refunds = [ self::refund( 1, '-10', '-10' ) ];

		$paid = $this->report( [ 'orders' => [ self::order( 1 ) ], 'refunds' => $refunds ] )->money['GHS'];
		self::assertSame( [ 1, 50.0, 10.0, 40.0, 7.5, 0.0, 0.0 ], [ $paid->paid_orders, $paid->charged, $paid->given_back, $paid->income(), $paid->income_tax(), $paid->unclear_refunds, $paid->not_paid ] );

		$unpaid = $this->report( [ 'orders' => [ self::order( 1, [ 'paid' => 0 ] ) ], 'refunds' => $refunds ] )->money['GHS'];
		self::assertSame( [ 0, 0.0, 0.0, 47.5 ], [ $unpaid->paid_orders, $unpaid->income(), $unpaid->given_back, $unpaid->not_paid ] );
	}

	public function test_an_unpaid_order_is_no_income_and_a_refund_of_it_is_not_taken_off(): void {
		$report = $this->report( [ 'orders' => [ self::order( 1, [ 'paid' => 0 ] ), self::order( 2, [ 'paid' => 0 ] ) ], 'refunds' => [ self::refund( 2, '-150' ) ] ] );
		$money  = $report->money['GHS'];
		self::assertSame( [ 0, 0.0, 0.0, 57.5 ], [ $money->paid_orders, $money->income(), $money->given_back, $money->not_paid ] );
	}

	public function test_a_fee_after_the_order_counts_with_its_order(): void {
		$fee    = static fn ( int $id, int $main, array $changes = [] ): array => self::order( $id, $changes + [ 'main_id' => $main, 'total' => '20', 'shipping' => '20', 'shipping_tax' => '0' ] );
		$report = $this->report(
			[
				'orders'  => [ self::order( 1, [ 'shipping' => '0', 'shipping_tax' => '0', 'fee_status' => 'settled' ] ), self::order( 2, [ 'status' => 'cancelled' ] ), self::order( 3, [ 'fee_status' => 'offered' ] ) ],
				'fees'    => [ $fee( 11, 1 ), $fee( 12, 1, [ 'status' => 'pending', 'paid' => 0 ] ), $fee( 13, 1, [ 'status' => 'cancelled' ] ), $fee( 14, 2 ) ],
				'refunds' => [ self::refund( 11, '-5', '-5' ) ],
			]
		);
		$money  = $report->money['GHS'];
		self::assertSame( [ 2, 1, 1 ], [ $report->orders(), $report->cancelled_orders, $report->fee_not_agreed ] );
		self::assertSame( [ 0, 0, 2 ], [ $report->with_delivery, $report->with_pickup, $report->with_neither ], 'Orders without a stored choice are counted as such.' );
		self::assertSame( [ 20.0, 5.0, 65.0, 20.0 ], [ $money->fees, $money->given_back, $money->income(), $money->not_paid ] );
	}

	public function test_too_many_orders_give_no_figures_instead_of_a_part(): void {
		$report = $this->report( [ 'orders' => [ self::order( 1 ), self::order( 2 ), self::order( 3 ) ] ], 2 );
		self::assertTrue( $report->too_many );
		self::assertSame( [ 0, [] ], [ $report->orders(), $report->money ] );
	}
}
