<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Pickup;

use CetechDeliveryEngine\Domain\Pickup\PickupAvailability;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use PHPUnit\Framework\TestCase;

/** Opening hours, closures, preparation and capacity. Unknown is never closed, full or zero. */
final class PickupScheduleTest extends TestCase {

	/** Tuesday. */
	private const NOW = '2026-12-01 10:00:00';

	/** @return array<string, array{0: string, 1: string}|null> Monday to Friday 09:00–17:00. */
	private static function week(): array {
		return array_fill_keys( [ 'mon', 'tue', 'wed', 'thu', 'fri' ], [ '09:00', '17:00' ] ) + [ 'sat' => null, 'sun' => null ];
	}

	private static function decide( ?PickupSchedule $schedule, array $booked = [], string $now = self::NOW, string $site = 'UTC', ?string $preferred = null ): PickupAvailability {
		return PickupAvailability::decide( $schedule, $booked, new \DateTimeImmutable( $now, new \DateTimeZone( 'UTC' ) ), new \DateTimeZone( $site ), $preferred );
	}

	public function test_a_location_with_nothing_set_can_be_chosen_and_states_no_day(): void {
		self::assertTrue( ( new PickupSchedule( 4 ) )->is_empty() );
		foreach ( [ null, new PickupSchedule( 4 ), new PickupSchedule( 4, weekly: self::week() ) ] as $schedule ) {
			$answer = self::decide( $schedule, [ '2026-12-01' => 999 ] );
			self::assertTrue( $answer->can_choose() );
			self::assertNull( $answer->day );
		}
	}

	public function test_a_holiday_of_the_shop_closes_the_day_without_becoming_part_of_the_schedule(): void {
		$schedule = new PickupSchedule( 4, weekly: self::week(), preparation_days: 1 );
		self::assertSame( '2026-12-02', self::decide( $schedule )->day->date );
		$closed = $schedule->with_holidays( [ '2026-12-02' ] );
		self::assertSame( '2026-12-03', self::decide( $closed )->day->date );
		self::assertSame( [], $closed->closures );
		self::assertTrue( ( new PickupSchedule( 4 ) )->with_holidays( [ '2026-12-02' ] )->is_empty() );
	}

	public function test_preparation_without_hours_treats_every_day_as_open_without_times(): void {
		$day = self::decide( new PickupSchedule( 4, preparation_days: 4 ) )->day;

		self::assertSame( [ '2026-12-05', null, null ], [ $day->date, $day->opens, $day->closes ] );
	}

	/** @dataProvider preparation_cases */
	public function test_preparation_counts_open_days( int $days, string $now, string $expected ): void {
		self::assertSame( $expected, self::decide( new PickupSchedule( 4, weekly: self::week(), preparation_days: $days ), now: $now )->day->date );
	}

	/** @return array<string, array{int, string, string}> */
	public static function preparation_cases(): array {
		return [
			'same day while open'                       => [ 0, '2026-12-01 16:59:59', '2026-12-01' ],
			'same day before opening'                   => [ 0, '2026-12-01 06:00:00', '2026-12-01' ],
			'at closing time the day is over'           => [ 0, '2026-12-01 17:00:00', '2026-12-02' ],
			'one open day'                              => [ 1, '2026-12-01 10:00:00', '2026-12-02' ],
			'after closing, preparation starts later'   => [ 1, '2026-12-01 18:00:00', '2026-12-03' ],
			'the weekend is not counted'                => [ 1, '2026-12-04 10:00:00', '2026-12-07' ],
			'placed on a closed day'                    => [ 1, '2026-12-05 10:00:00', '2026-12-08' ],
		];
	}

	public function test_closed_periods_include_both_ends_and_are_not_preparation_days(): void {
		$schedule = new PickupSchedule( 4, weekly: self::week(), closures: [ [ 'from' => '2026-12-02', 'to' => '2026-12-04', 'note' => '' ] ], preparation_days: 1 );

		self::assertNull( $schedule->hours_on( '2026-12-02' ) );
		self::assertNull( $schedule->hours_on( '2026-12-04' ) );
		self::assertSame( [ '09:00', '17:00' ], $schedule->hours_on( '2026-12-07' ) );
		self::assertSame( '2026-12-07', self::decide( $schedule )->day->date );
	}

	public function test_the_day_is_read_in_the_locations_own_time_zone(): void {
		$now = '2026-12-01 20:00:00';

		self::assertSame( '2026-12-02', self::decide( new PickupSchedule( 4, 'Asia/Tokyo', preparation_days: 0 ), now: $now )->day->date );
		self::assertSame( 'Asia/Tokyo', self::decide( new PickupSchedule( 4, 'Asia/Tokyo', preparation_days: 0 ), now: $now )->day->timezone );
		self::assertSame( '2026-12-02', self::decide( new PickupSchedule( 4, preparation_days: 0 ), now: $now, site: 'Asia/Tokyo' )->day->date );
		self::assertSame( '2026-12-01', self::decide( new PickupSchedule( 4, preparation_days: 0 ), now: $now )->day->date );
	}

	public function test_a_taken_day_moves_the_next_order_to_the_next_open_day(): void {
		$schedule = new PickupSchedule( 4, weekly: self::week(), daily_capacity: 2, preparation_days: 3 );

		self::assertSame( '2026-12-04', self::decide( $schedule, [ '2026-12-04' => 1 ] )->day->date );
		self::assertSame( '2026-12-07', self::decide( $schedule, [ '2026-12-04' => 2 ] )->day->date );
	}

	public function test_full_and_closed_are_told_apart_and_only_stated_when_known(): void {
		$full = new PickupSchedule( 4, daily_capacity: 1, preparation_days: 0, booking_window_days: 1 );
		self::assertSame( PickupAvailability::FULL, self::decide( $full, [ '2026-12-01' => 1, '2026-12-02' => 1 ] )->state );
		self::assertSame( PickupAvailability::OPEN, self::decide( $full, [ '2026-12-01' => 1 ] )->state );

		self::assertSame( PickupAvailability::CLOSED, self::decide( new PickupSchedule( 4, weekly: array_fill_keys( PickupSchedule::DAYS, null ) ) )->state );
		self::assertSame( PickupAvailability::CLOSED, self::decide( new PickupSchedule( 4, closures: [ [ 'from' => '2026-11-01', 'to' => '2028-01-31', 'note' => '' ] ] ) )->state );
	}

	public function test_the_day_a_customer_was_shown_is_kept_while_it_is_possible(): void {
		$schedule = new PickupSchedule( 4, weekly: self::week(), daily_capacity: 1, preparation_days: 0 );

		self::assertSame( '2026-12-03', self::decide( $schedule, preferred: '2026-12-03' )->day->date );
		self::assertSame( '2026-12-01', self::decide( $schedule, [ '2026-12-03' => 1 ], preferred: '2026-12-03' )->day->date );
		self::assertSame( '2026-12-01', self::decide( $schedule, preferred: '2026-12-05' )->day->date, 'A Saturday is closed.' );
		self::assertSame( '2026-12-01', self::decide( $schedule, preferred: '2026-11-30' )->day->date, 'A past day is gone.' );
	}

	/** @dataProvider invalid_schedules */
	public function test_values_that_cannot_be_true_are_rejected( \Closure $make ): void {
		$this->expectException( \InvalidArgumentException::class );
		$make();
	}

	/** @return array<string, array{\Closure}> */
	public static function invalid_schedules(): array {
		return [
			'capacity without preparation' => [ static fn () => new PickupSchedule( 4, daily_capacity: 5 ) ],
			'zero capacity'                => [ static fn () => new PickupSchedule( 4, daily_capacity: 0, preparation_days: 1 ) ],
			'half a week'                  => [ static fn () => new PickupSchedule( 4, weekly: [ 'mon' => null ] ) ],
			'closes before it opens'       => [ static fn () => new PickupSchedule( 4, weekly: [ 'mon' => [ '17:00', '09:00' ] ] + self::week() ) ],
			'closure ends before it starts' => [ static fn () => new PickupSchedule( 4, closures: [ [ 'from' => '2026-12-02', 'to' => '2026-12-01', 'note' => '' ] ] ) ],
			'a day that does not exist'    => [ static fn () => new PickupSchedule( 4, closures: [ [ 'from' => '2026-02-30', 'to' => '2026-03-01', 'note' => '' ] ] ) ],
			'unknown time zone'            => [ static fn () => new PickupSchedule( 4, 'Mars/Base' ) ],
			'no location'                  => [ static fn () => new PickupSchedule( 0 ) ],
		];
	}
}
