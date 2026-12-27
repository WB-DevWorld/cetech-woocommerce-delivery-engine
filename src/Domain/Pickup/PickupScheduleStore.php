<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Pickup;

/**
 * Pickup schedules and the collection days orders hold. Every method throws when the database
 * cannot answer, so a failed read is never taken for "no limit" or "no bookings".
 *
 * A reservation is one order at one Pickup Location, whatever the number of items. It counts
 * towards capacity while it is held and, for an order not yet confirmed, until `held_until`.
 */
interface PickupScheduleStore {

	/** @return array<int, PickupSchedule> Keyed by Pickup Location id; a location without a schedule is absent. */
	public function schedules(): array;

	/** Saves the schedule, or removes it when it is empty. Reservations are kept. */
	public function save( PickupSchedule $schedule ): void;

	public function delete_schedule( int $location_id ): void;

	/**
	 * Orders holding each day from $from_date on, leaving some orders out.
	 *
	 * @param list<int> $except_order_ids
	 * @return array<string, int> Keyed by Y-m-d.
	 */
	public function booked( int $location_id, string $from_date, \DateTimeImmutable $now, array $except_order_ids = [] ): array;

	/** @return array<int, PickupReservation> The order's reservations, keyed by Pickup Location id. Inside locked() this is what is saved now. */
	public function reservations( int $order_id ): array;

	/**
	 * Runs $work in one transaction while no other order can reserve at these locations. An
	 * exception undoes everything $work wrote.
	 *
	 * @template T
	 * @param list<int>                                  $location_ids
	 * @param callable(array<int, PickupSchedule>): T    $work Receives the current schedules of the locked locations.
	 * @return T
	 */
	public function locked( array $location_ids, callable $work ): mixed;

	/** Holds a day for the order, replacing any earlier reservation at that location. Call inside locked(). */
	public function hold( PickupReservation $reservation ): void;

	/** Gives the day back. */
	public function release( int $order_id, int $location_id ): void;
}
