<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Pickup;

use CetechDeliveryEngine\Application\Pickup\PickupScheduleService;
use CetechDeliveryEngine\Domain\Pickup\PickupAvailability;
use CetechDeliveryEngine\Domain\Pickup\PickupRefusal;
use CetechDeliveryEngine\Domain\Pickup\PickupReservation;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Tests\Support\Pickup\InMemoryPickupScheduleStore;
use PHPUnit\Framework\TestCase;

/** Holding, keeping and giving back collection days. */
final class PickupScheduleServiceTest extends TestCase {

	private InMemoryPickupScheduleStore $store;
	private \DateTimeImmutable $now;
	/** @var list<int> */
	private array $own_orders = [];

	protected function setUp(): void {
		$this->now   = new \DateTimeImmutable( '2026-12-01 10:00:00', new \DateTimeZone( 'UTC' ) );
		$this->store = new InMemoryPickupScheduleStore( new PickupSchedule( 4, daily_capacity: 1, preparation_days: 0, booking_window_days: 1 ) );
	}

	private function service(): PickupScheduleService {
		return new PickupScheduleService( $this->store, static fn (): \DateTimeZone => new \DateTimeZone( 'UTC' ), fn (): array => $this->own_orders, fn (): \DateTimeImmutable => $this->now );
	}

	/** @return array<int, string> */
	private function secure( int $order_id, array $shown = [], array $locations = [ 4 ] ): array {
		return array_map( static fn ( $day ): string => $day->date, $this->service()->secure( $order_id, $locations, $shown, $this->now->modify( '+60 minutes' ) ) );
	}

	/** @return array{0: array<int, string>, 1: list<int>} The days held, and the orders that gave way. */
	private function secure_after_own( int $order_id, array $shown, array $locations = [ 4 ] ): array {
		$gave_way = [];
		$days     = $this->service()->secure( $order_id, $locations, $shown, $this->now->modify( '+60 minutes' ), $gave_way );

		return [ array_map( static fn ( $day ): string => $day->date, $days ), $gave_way ];
	}

	private function refusal( int $order_id, array $shown = [], array $locations = [ 4 ] ): PickupRefusal {
		try {
			$this->secure( $order_id, $shown, $locations );
		} catch ( PickupRefusal $refusal ) {
			return $refusal;
		}
		self::fail( 'The order should have been refused.' );
	}

	public function test_orders_fill_the_days_in_turn_and_then_are_refused(): void {
		self::assertSame( [ 4 => '2026-12-01' ], $this->secure( 1 ) );
		self::assertSame( [ 4 => '2026-12-02' ], $this->secure( 2 ) );
		self::assertSame( PickupAvailability::FULL, $this->refusal( 3 )->reason );
		self::assertSame( [], $this->store->reservations( 3 ) );
		self::assertFalse( $this->service()->availability( 4 )->can_choose() );
	}

	public function test_a_location_with_nothing_set_takes_every_order_and_holds_nothing(): void {
		for ( $order = 1; $order < 6; ++$order ) {
			self::assertSame( [], $this->secure( $order, locations: [ 9 ] ) );
		}
		self::assertSame( [], $this->store->reservations );
		self::assertTrue( $this->service()->availability( 9 )->can_choose() );
	}

	public function test_the_same_order_never_takes_a_second_place(): void {
		$this->secure( 1 );
		self::assertSame( [ 4 => '2026-12-01' ], $this->secure( 1 ) );
		self::assertSame( [ 4 => '2026-12-01' ], $this->secure( 1, [ 4 => '2026-12-01' ] ) );
		self::assertCount( 1, $this->store->reservations );
	}

	public function test_a_day_taken_since_it_was_shown_is_refused_with_the_new_day(): void {
		$this->secure( 1 );
		$refusal = $this->refusal( 2, [ 4 => '2026-12-01' ] );

		self::assertSame( [ PickupRefusal::CHANGED, '2026-12-02' ], [ $refusal->reason, $refusal->day->date ] );
		self::assertSame( [], $this->store->reservations( 2 ) );
		self::assertSame( [ 4 => '2026-12-02' ], $this->secure( 2, [ 4 => '2026-12-02' ] ) );
	}

	public function test_one_full_location_refuses_the_whole_order_and_holds_nothing(): void {
		$this->store->save( new PickupSchedule( 3, daily_capacity: 1, preparation_days: 0 ) );
		$this->secure( 1 );
		$this->secure( 2 );

		self::assertSame( 4, $this->refusal( 5, locations: [ 3, 4 ] )->location_id );
		self::assertSame( [], $this->store->reservations( 5 ) );
	}

	public function test_an_unpaid_order_gives_its_place_back_when_its_hold_ends(): void {
		$this->secure( 1 );
		$this->now = $this->now->modify( '+61 minutes' );

		self::assertSame( [ 4 => '2026-12-01' ], $this->secure( 2 ) );
	}

	public function test_a_paid_order_keeps_its_place_for_good(): void {
		$this->secure( 1 );
		self::assertSame( [], $this->service()->confirm( 1 ) );
		self::assertNull( $this->store->reservations( 1 )[4]->held_until );
		$this->now = $this->now->modify( '+61 minutes' );

		self::assertSame( [ 4 => '2026-12-02' ], $this->secure( 2 ) );
	}

	public function test_a_payment_after_the_hold_ended_gets_the_next_day_with_room(): void {
		$this->secure( 1 );
		$this->now = $this->now->modify( '+61 minutes' );
		$this->secure( 2 );
		$change = $this->service()->confirm( 1 )[4];

		self::assertSame( [ '2026-12-02', true, false ], [ $change['day']->date, $change['moved'], $change['over'] ] );
	}

	public function test_a_late_payment_with_no_room_left_keeps_its_day_and_is_reported(): void {
		$this->secure( 1 );
		$this->now = $this->now->modify( '+61 minutes' );
		$this->secure( 2 );
		$this->secure( 3 );
		$change = $this->service()->confirm( 1 )[4];

		self::assertSame( [ '2026-12-01', false, true ], [ $change['day']->date, $change['moved'], $change['over'] ] );
		self::assertSame( 2, $this->service()->upcoming( 4 )['2026-12-01'] );
	}

	public function test_a_released_order_gives_its_place_back_and_can_return(): void {
		$this->secure( 1 );
		$this->service()->confirm( 1 );
		$this->service()->release( 1 );
		self::assertSame( [ 4 => '2026-12-01' ], $this->secure( 2 ) );

		self::assertSame( '2026-12-02', $this->service()->confirm( 1 )[4]['day']->date );
	}

	public function test_the_customers_own_unpaid_order_does_not_block_them(): void {
		$this->secure( 1 );
		$this->secure( 2 );
		self::assertFalse( $this->service()->availability( 4 )->can_choose() );
		$this->own_orders = [ 2 ];

		self::assertSame( '2026-12-02', $this->service()->availability( 4 )->day->date );
	}

	public function test_a_paid_order_left_in_the_session_still_counts(): void {
		$this->secure( 1 );
		$this->secure( 2 );
		$this->service()->confirm( 2 );
		$this->own_orders = [ 2 ];

		self::assertFalse( $this->service()->availability( 4 )->can_choose() );
	}

	public function test_a_new_order_takes_the_place_of_the_customers_own_unpaid_order(): void {
		$this->secure( 1 );
		$this->own_orders = [ 1 ];
		$shown            = [ 4 => $this->service()->availability( 4 )->day->date ];

		self::assertSame( [ 4 => '2026-12-01' ], $shown );
		self::assertSame( [ $shown, [ 1 ] ], $this->secure_after_own( 2, $shown ), 'What the page shows is what the order gets.' );
		self::assertSame( [ false, true ], [ $this->service()->holds( 1 ), $this->service()->holds( 2 ) ] );
	}

	public function test_a_new_order_leaves_the_earlier_one_alone_when_there_is_room(): void {
		$this->store->save( new PickupSchedule( 4, daily_capacity: 2, preparation_days: 0, booking_window_days: 1 ) );
		$this->secure( 1 );
		$this->own_orders = [ 1 ];

		self::assertSame( [ [ 4 => '2026-12-01' ], [] ], $this->secure_after_own( 2, [ 4 => '2026-12-01' ] ) );
		self::assertTrue( $this->service()->holds( 1 ) );
	}

	public function test_another_customers_unpaid_order_never_gives_way(): void {
		$this->secure( 1 );

		self::assertSame( PickupRefusal::CHANGED, $this->refusal( 2, [ 4 => '2026-12-01' ] )->reason );
		self::assertTrue( $this->service()->holds( 1 ) );
	}

	public function test_an_own_order_that_is_paid_or_accepted_never_gives_way(): void {
		$this->secure( 1 );
		$this->service()->confirm( 1 );
		$this->own_orders = [ 1 ];

		self::assertSame( PickupRefusal::CHANGED, $this->refusal( 2, [ 4 => '2026-12-01' ] )->reason );
		self::assertNull( $this->store->reservations( 1 )[4]->held_until );
	}

	public function test_a_new_order_that_is_refused_elsewhere_leaves_the_earlier_place_alone(): void {
		$this->store->save( new PickupSchedule( 5, daily_capacity: 1, preparation_days: 0, booking_window_days: 1 ) );
		$this->secure( 1 );
		$this->secure( 8, locations: [ 5 ] );
		$this->secure( 9, locations: [ 5 ] );
		$this->own_orders = [ 1 ];
		$gave_way         = [];
		try {
			$this->service()->secure( 2, [ 4, 5 ], [ 4 => '2026-12-01' ], $this->now->modify( '+60 minutes' ), $gave_way );
			self::fail( 'Location 5 is full.' );
		} catch ( PickupRefusal $refusal ) {
			self::assertSame( [ 5, [] ], [ $refusal->location_id, $gave_way ] );
		}
		self::assertTrue( $this->service()->holds( 1 ) );
	}

	public function test_an_earlier_order_does_not_give_way_when_that_would_not_help(): void {
		$this->secure( 1 );
		$this->secure( 3 );
		$this->own_orders = [ 3 ];

		self::assertSame( PickupRefusal::CHANGED, $this->refusal( 2, [ 4 => '2026-12-01' ] )->reason, 'Day one belongs to somebody else.' );
		self::assertTrue( $this->service()->holds( 3 ) );
		self::assertSame( [ [ 4 => '2026-12-02' ], [ 3 ] ], $this->secure_after_own( 2, [ 4 => '2026-12-02' ] ) );
	}

	public function test_an_order_that_gives_way_gives_all_its_places_back(): void {
		$this->store->save( new PickupSchedule( 5, daily_capacity: 1, preparation_days: 0 ) );
		$this->secure( 1, locations: [ 4, 5 ] );
		$this->own_orders = [ 1 ];

		self::assertSame( [ [ 4 => '2026-12-01' ], [ 1 ] ], $this->secure_after_own( 2, [ 4 => '2026-12-01' ] ) );
		self::assertFalse( $this->service()->holds( 1 ) );
	}

	public function test_an_order_that_gave_way_and_is_paid_after_all_gets_the_next_day(): void {
		$this->secure( 1 );
		$this->own_orders = [ 1 ];
		$this->secure( 2, [ 4 => '2026-12-01' ] );
		$change = $this->service()->confirm( 1 )[4];

		self::assertSame( [ '2026-12-02', true, false ], [ $change['day']->date, $change['moved'], $change['over'] ] );
		self::assertSame( '2026-12-01', $this->store->reservations( 2 )[4]->date );
	}

	public function test_paying_later_keeps_a_day_that_is_still_held(): void {
		$this->secure( 1 );
		$this->now = $this->now->modify( '+50 minutes' );
		$this->store->save( new PickupSchedule( 4, closures: [ [ 'from' => '2026-12-01', 'to' => '2026-12-01', 'note' => '' ] ], daily_capacity: 1, preparation_days: 0 ) );

		self::assertSame( [ 4 => '2026-12-01' ], $this->secure( 1 ) );
		self::assertEquals( $this->now->modify( '+60 minutes' ), $this->store->reservations( 1 )[4]->held_until );
	}

	public function test_a_location_dropped_from_the_order_is_given_back(): void {
		$this->secure( 1 );
		self::assertSame( [], $this->secure( 1, locations: [] ) );
		self::assertFalse( $this->store->reservations( 1 )[4]->held );
	}

	public function test_an_order_confirmed_after_staff_removed_the_schedule_keeps_its_day(): void {
		$this->store->hold( new PickupReservation( 1, 4, '2026-12-01', true, $this->now->modify( '-1 minute' ) ) );
		$this->store->delete_schedule( 4 );

		self::assertSame( [], $this->service()->confirm( 1 ) );
		self::assertNull( $this->store->reservations( 1 )[4]->held_until );
	}

	public function test_one_page_reads_the_schedules_once(): void {
		$service = $this->service();
		$service->availability( 4 );
		$service->availability( 4 );
		$service->availability( 9 );

		self::assertSame( 1, $this->store->reads );
	}
}
