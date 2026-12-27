<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Pickup;

use CetechDeliveryEngine\Domain\Pickup\PickupReservation;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Domain\Pickup\PickupScheduleStore;

/** One process only: locked() undoes writes after an exception, but real contention is proven on the database. */
final class InMemoryPickupScheduleStore implements PickupScheduleStore {

	/** @var array<int, PickupSchedule> */
	public array $schedules = [];

	/** @var array<string, PickupReservation> Keyed "order:location". */
	public array $reservations = [];

	public bool $broken = false;

	public int $reads = 0;

	public function __construct( PickupSchedule ...$schedules ) {
		foreach ( $schedules as $schedule ) {
			$this->save( $schedule );
		}
	}

	public function schedules(): array {
		$this->check();
		++$this->reads;

		return $this->schedules;
	}

	public function save( PickupSchedule $schedule ): void {
		$this->check();
		if ( $schedule->is_empty() ) {
			unset( $this->schedules[ $schedule->location_id ] );

			return;
		}
		$this->schedules[ $schedule->location_id ] = $schedule;
	}

	public function delete_schedule( int $location_id ): void {
		$this->check();
		unset( $this->schedules[ $location_id ] );
	}

	public function booked( int $location_id, string $from_date, \DateTimeImmutable $now, array $except_order_ids = [] ): array {
		$this->check();
		$out = [];
		foreach ( $this->reservations as $r ) {
			if ( $location_id === $r->location_id && $r->date >= $from_date && ! in_array( $r->order_id, $except_order_ids, true ) && $r->counts( $now ) ) {
				$out[ $r->date ] = ( $out[ $r->date ] ?? 0 ) + 1;
			}
		}

		return $out;
	}

	public function reservations( int $order_id ): array {
		$this->check();
		$out = [];
		foreach ( $this->reservations as $r ) {
			if ( $order_id === $r->order_id ) {
				$out[ $r->location_id ] = $r;
			}
		}
		ksort( $out );

		return $out;
	}

	public function locked( array $location_ids, callable $work ): mixed {
		$this->check();
		$before = $this->reservations;
		try {
			return $work( array_intersect_key( $this->schedules, array_flip( $location_ids ) ) );
		} catch ( \Throwable $error ) {
			$this->reservations = $before;
			throw $error;
		}
	}

	public function hold( PickupReservation $reservation ): void {
		$this->check();
		$this->reservations[ $reservation->order_id . ':' . $reservation->location_id ] = $reservation;
	}

	public function release( int $order_id, int $location_id ): void {
		$this->check();
		$key = $order_id . ':' . $location_id;
		if ( isset( $this->reservations[ $key ] ) ) {
			$this->reservations[ $key ] = new PickupReservation( $order_id, $location_id, $this->reservations[ $key ]->date, false );
		}
	}

	private function check(): void {
		if ( $this->broken ) {
			throw new \RuntimeException( 'The database cannot answer.' );
		}
	}
}
