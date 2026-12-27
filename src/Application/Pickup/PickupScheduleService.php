<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Pickup;

use CetechDeliveryEngine\Domain\Pickup\PickupAvailability;
use CetechDeliveryEngine\Domain\Pickup\PickupCollectionDay;
use CetechDeliveryEngine\Domain\Pickup\PickupRefusal;
use CetechDeliveryEngine\Domain\Pickup\PickupReservation;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Domain\Pickup\PickupScheduleStore;

/**
 * Which Pickup Locations can be chosen now, and the collection day each order holds.
 *
 * What a page shows is a reading, not a promise: another customer may take the last place a
 * moment later. secure() decides, one order at a time per location, before payment starts.
 */
final class PickupScheduleService {

	private \Closure $site_zone;
	private \Closure $clock;
	private \Closure $own_orders;
	private \Closure $holidays;

	/** @var array<int, PickupSchedule>|null */
	private ?array $schedules = null;

	/** @var array<int, PickupAvailability> */
	private array $availability = [];

	/**
	 * @param callable(): \DateTimeZone               $site_zone
	 * @param (callable(): list<int>)|null            $own_orders Orders this customer placed and has not paid, newest last. Never found by a typed email.
	 * @param (callable(): \DateTimeImmutable)|null   $clock      Only for tests.
	 * @param (callable(): list<string>)|null         $holidays   Days (Y-m-d) on which the shop's holiday list closes pickup.
	 */
	public function __construct( private readonly PickupScheduleStore $store, callable $site_zone, ?callable $own_orders = null, ?callable $clock = null, ?callable $holidays = null ) {
		$this->site_zone  = \Closure::fromCallable( $site_zone );
		$this->own_orders = \Closure::fromCallable( $own_orders ?? static fn (): array => [] );
		$this->clock      = \Closure::fromCallable( $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
		$this->holidays   = \Closure::fromCallable( $holidays ?? static fn (): array => [] );
	}

	/**
	 * Read once per page request. A place held by the customer's own unpaid order counts as theirs, so
	 * a second attempt after a failed payment is not told that the last place is taken. secure() follows
	 * the same rule.
	 */
	public function availability( int $location_id ): PickupAvailability {
		if ( ! isset( $this->availability[ $location_id ] ) ) {
			$this->schedules                  ??= $this->store->schedules();
			$schedule                           = $this->schedules[ $location_id ] ?? null;
			$own                                = null === $schedule?->daily_capacity ? [] : $this->unpaid_places( ( $this->own_orders )(), $location_id );
			$this->availability[ $location_id ] = $this->decide( $schedule, array_keys( $own ), [] === $own ? null : end( $own )->date );
		}

		return $this->availability[ $location_id ];
	}

	/**
	 * Holds a collection day for an order at each of its Pickup Locations, or refuses the whole
	 * order. Asking again for the same order moves its hold; it never takes a second place.
	 *
	 * When only the customer's own unpaid order stands in the way, that order gives its place to this
	 * one in the same transaction. Paid and accepted orders, and orders of other customers, never do.
	 *
	 * @param list<int>          $location_ids
	 * @param array<int, string> $shown      The day (Y-m-d) the customer last saw per location.
	 * @param \DateTimeImmutable $held_until When an order that is never confirmed gives its place back.
	 * @param list<int>          $gave_way   Filled with the customer's unpaid orders that gave their places away.
	 * @return array<int, PickupCollectionDay> Keyed by location; a location without a worked-out day is absent.
	 * @throws PickupRefusal
	 */
	public function secure( int $order_id, array $location_ids, array $shown, \DateTimeImmutable $held_until, array &$gave_way = [] ): array {
		$location_ids = array_values( array_unique( $location_ids ) );
		$previous     = $this->store->reservations( $order_id );
		$own_orders   = array_values( array_diff( ( $this->own_orders )(), [ $order_id ] ) );
		$own_places   = array_map( fn ( int $id ): array => array_keys( $this->store->reservations( $id ) ), $own_orders );
		$locked       = array_values( array_unique( [ ...$location_ids, ...array_keys( $previous ), ...array_merge( ...$own_places ) ] ) );

		[ $days, $gave_way ] = $this->store->locked(
			$locked,
			function ( array $schedules ) use ( $order_id, $location_ids, $shown, $held_until, $previous, $own_orders, $locked ): array {
				$days     = [];
				$gave_way = [];
				foreach ( $location_ids as $id ) {
					$own = $previous[ $id ] ?? null;
					if ( ! isset( $shown[ $id ] ) && isset( $schedules[ $id ] ) && true === $own?->counts( ( $this->clock )() ) ) {
						// Paying for an order that still holds its day: keep it, for longer.
						$this->store->hold( new PickupReservation( $order_id, $id, $own->date, true, null === $own->held_until ? null : $held_until ) );
						$days[ $id ] = $this->day_of( $schedules[ $id ], $own->date );
						continue;
					}
					$wanted   = $shown[ $id ] ?? $own?->date;
					$decision = $this->decide( $schedules[ $id ] ?? null, [ $order_id ], $wanted );
					if ( ! $decision->can_choose() || ( null !== $wanted && null !== $decision->day && $wanted !== $decision->day->date ) ) {
						$places  = null === ( $schedules[ $id ] ?? null )?->daily_capacity ? [] : $this->unpaid_places( $own_orders, $id );
						$without = [] === $places ? $decision : $this->decide( $schedules[ $id ], [ $order_id, ...array_keys( $places ) ], $wanted );
						if ( null !== $without->day && $without->day->date !== $decision->day?->date ) {
							foreach ( array_keys( array_filter( $places, static fn ( PickupReservation $place ): bool => $place->date === $without->day->date ) ) as $own_order_id ) {
								foreach ( array_intersect( array_keys( $this->store->reservations( $own_order_id ) ), $locked ) as $place_id ) {
									$this->store->release( $own_order_id, $place_id );
								}
								$gave_way[] = $own_order_id;
							}
							$decision = $without;
						}
					}
					if ( ! $decision->can_choose() ) {
						throw new PickupRefusal( $id, $decision->state );
					}
					if ( null === $decision->day ) {
						continue;
					}
					if ( isset( $shown[ $id ] ) && $shown[ $id ] !== $decision->day->date ) {
						throw new PickupRefusal( $id, PickupRefusal::CHANGED, $decision->day );
					}
					$this->store->hold( new PickupReservation( $order_id, $id, $decision->day->date, true, $held_until ) );
					$days[ $id ] = $decision->day;
				}
				foreach ( array_diff( array_keys( $previous ), array_keys( $days ) ) as $id ) {
					$this->store->release( $order_id, $id );
				}

				return [ $days, $gave_way ];
			}
		);
		$this->forget();

		return $days;
	}

	/**
	 * Keeps the order's days for good once it is paid or accepted.
	 *
	 * An order confirmed after its hold ended (a late payment, a cancelled order taken back) gets
	 * its day again if there is room, else the next day with room. The order is already accepted, so
	 * when no day has room it keeps its day over the limit and staff are told.
	 *
	 * @return array<int, array{day: PickupCollectionDay, moved: bool, over: bool}> Only the locations staff should look at, or whose day came back.
	 */
	public function confirm( int $order_id ): array {
		$pending = array_filter( $this->store->reservations( $order_id ), static fn ( PickupReservation $r ): bool => ! $r->held || null !== $r->held_until );
		if ( [] === $pending ) {
			return [];
		}

		$changes = $this->store->locked(
			array_keys( $pending ),
			function ( array $schedules ) use ( $order_id ): array {
				$changes = [];
				foreach ( $this->store->reservations( $order_id ) as $id => $reservation ) {
					if ( $reservation->held && null === $reservation->held_until ) {
						continue;
					}
					if ( ! isset( $schedules[ $id ] ) || $reservation->counts( ( $this->clock )() ) ) {
						$this->store->hold( new PickupReservation( $order_id, $id, $reservation->date ) );
						continue;
					}
					$day  = $this->decide( $schedules[ $id ], [ $order_id ], $reservation->date )->day;
					$over = null === $day;
					$day ??= $this->day_of( $schedules[ $id ], $reservation->date );
					$this->store->hold( new PickupReservation( $order_id, $id, $day->date ) );
					$changes[ $id ] = [ 'day' => $day, 'moved' => $day->date !== $reservation->date, 'over' => $over ];
				}

				return $changes;
			}
		);
		$this->forget();

		return $changes;
	}

	/** Whether the order still has a collection place that counts. */
	public function holds( int $order_id ): bool {
		return [] !== array_filter( $this->store->reservations( $order_id ), fn ( PickupReservation $r ): bool => $r->counts( ( $this->clock )() ) );
	}

	/** Gives the order's days back to other customers. */
	public function release( int $order_id ): void {
		$held = array_keys( array_filter( $this->store->reservations( $order_id ), static fn ( PickupReservation $r ): bool => $r->held ) );
		if ( [] === $held ) {
			return;
		}
		// Taking the location's turn keeps this from clashing with an order being placed there.
		$this->store->locked(
			$held,
			function () use ( $order_id, $held ): void {
				foreach ( $held as $id ) {
					$this->store->release( $order_id, $id );
				}
			}
		);
		$this->forget();
	}

	/**
	 * For staff: orders planned per day from today on.
	 *
	 * @return array<string, int>
	 */
	public function upcoming( int $location_id ): array {
		$schedule = $this->store->schedules()[ $location_id ] ?? null;
		$booked   = $this->store->booked( $location_id, $this->today( $schedule ), ( $this->clock )() );
		ksort( $booked, SORT_STRING );

		return $booked;
	}

	/**
	 * The places these orders hold at a location while they are neither paid nor accepted.
	 *
	 * @param list<int> $order_ids
	 * @return array<int, PickupReservation> Keyed by order id, in the order given.
	 */
	private function unpaid_places( array $order_ids, int $location_id ): array {
		$places = [];
		foreach ( $order_ids as $order_id ) {
			$place = $this->store->reservations( $order_id )[ $location_id ] ?? null;
			if ( null !== $place?->held_until && $place->counts( ( $this->clock )() ) ) {
				$places[ $order_id ] = $place;
			}
		}

		return $places;
	}

	/** @param list<int> $except_order_ids Orders whose places count as free. */
	private function decide( ?PickupSchedule $schedule, array $except_order_ids = [], ?string $preferred = null ): PickupAvailability {
		$now    = ( $this->clock )();
		$booked = null === $schedule || null === $schedule->daily_capacity
			? []
			: $this->store->booked( $schedule->location_id, $this->today( $schedule ), $now, $except_order_ids );

		return PickupAvailability::decide( $schedule?->with_holidays( ( $this->holidays )() ), $booked, $now, ( $this->site_zone )(), $preferred );
	}

	private function day_of( PickupSchedule $schedule, string $date ): PickupCollectionDay {
		$hours = $schedule->hours_on( $date ) ?? [ null, null ];

		return new PickupCollectionDay( $date, $schedule->zone( ( $this->site_zone )() )->getName(), $hours[0], $hours[1] );
	}

	private function today( ?PickupSchedule $schedule ): string {
		$site = ( $this->site_zone )();

		return ( $this->clock )()->setTimezone( null === $schedule ? $site : $schedule->zone( $site ) )->format( 'Y-m-d' );
	}

	private function forget(): void {
		$this->schedules    = null;
		$this->availability = [];
	}
}
