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
	private \Closure $own_order;
	private \Closure $holidays;

	/** @var array<int, PickupSchedule>|null */
	private ?array $schedules = null;

	/** @var array<int, PickupAvailability> */
	private array $availability = [];

	/**
	 * @param callable(): \DateTimeZone               $site_zone
	 * @param (callable(): int)|null                  $own_order The unpaid order this customer is still checking out, or 0.
	 * @param (callable(): \DateTimeImmutable)|null   $clock     Only for tests.
	 * @param (callable(): list<string>)|null         $holidays  Days (Y-m-d) on which the shop's holiday list closes pickup.
	 */
	public function __construct( private readonly PickupScheduleStore $store, callable $site_zone, ?callable $own_order = null, ?callable $clock = null, ?callable $holidays = null ) {
		$this->site_zone = \Closure::fromCallable( $site_zone );
		$this->own_order = \Closure::fromCallable( $own_order ?? static fn (): int => 0 );
		$this->clock     = \Closure::fromCallable( $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
		$this->holidays  = \Closure::fromCallable( $holidays ?? static fn (): array => [] );
	}

	/**
	 * Read once per page request. A place held by the customer's own unpaid order counts as theirs, so
	 * a second attempt after a failed payment is not told that the last place is taken.
	 */
	public function availability( int $location_id ): PickupAvailability {
		if ( ! isset( $this->availability[ $location_id ] ) ) {
			$this->schedules                  ??= $this->store->schedules();
			$schedule                           = $this->schedules[ $location_id ] ?? null;
			$order_id                           = null === $schedule?->daily_capacity ? 0 : ( $this->own_order )();
			$own                                = $order_id > 0 ? ( $this->store->reservations( $order_id )[ $location_id ] ?? null ) : null;
			$is_own                             = null !== $own?->held_until && $own->counts( ( $this->clock )() );
			$this->availability[ $location_id ] = $this->decide( $schedule, $is_own ? $order_id : 0, $is_own ? $own->date : null );
		}

		return $this->availability[ $location_id ];
	}

	/**
	 * Holds a collection day for an order at each of its Pickup Locations, or refuses the whole
	 * order. Asking again for the same order moves its hold; it never takes a second place.
	 *
	 * @param list<int>          $location_ids
	 * @param array<int, string> $shown      The day (Y-m-d) the customer last saw per location.
	 * @param \DateTimeImmutable $held_until When an order that is never confirmed gives its place back.
	 * @return array<int, PickupCollectionDay> Keyed by location; a location without a worked-out day is absent.
	 * @throws PickupRefusal
	 */
	public function secure( int $order_id, array $location_ids, array $shown, \DateTimeImmutable $held_until ): array {
		$location_ids = array_values( array_unique( $location_ids ) );
		$previous     = $this->store->reservations( $order_id );
		$days         = $this->store->locked(
			array_values( array_unique( [ ...$location_ids, ...array_keys( $previous ) ] ) ),
			function ( array $schedules ) use ( $order_id, $location_ids, $shown, $held_until, $previous ): array {
				$days = [];
				foreach ( $location_ids as $id ) {
					$own = $previous[ $id ] ?? null;
					if ( ! isset( $shown[ $id ] ) && isset( $schedules[ $id ] ) && true === $own?->counts( ( $this->clock )() ) ) {
						// Paying for an order that still holds its day: keep it, for longer.
						$this->store->hold( new PickupReservation( $order_id, $id, $own->date, true, null === $own->held_until ? null : $held_until ) );
						$days[ $id ] = $this->day_of( $schedules[ $id ], $own->date );
						continue;
					}
					$decision = $this->decide( $schedules[ $id ] ?? null, $order_id, $shown[ $id ] ?? $own?->date );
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

				return $days;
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
					$day  = $this->decide( $schedules[ $id ], $order_id, $reservation->date )->day;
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

	private function decide( ?PickupSchedule $schedule, int $except_order_id = 0, ?string $preferred = null ): PickupAvailability {
		$now    = ( $this->clock )();
		$booked = null === $schedule || null === $schedule->daily_capacity
			? []
			: $this->store->booked( $schedule->location_id, $this->today( $schedule ), $now, $except_order_id );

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
