<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Pickup;

/**
 * Opening hours, closures and capacity of one Pickup Location (DE-PICKUP-004).
 *
 * Every fact may be unknown (null), and unknown never means closed, full or zero:
 * - no weekly hours: every day counts as open, without times;
 * - no daily capacity: any number of orders per day;
 * - no preparation days: no collection day is worked out or shown, so nothing is counted;
 * - no booking window: customers may be given any day up to SEARCH_DAYS ahead.
 */
final class PickupSchedule {

	public const DAYS = [ 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ];

	/** How far ahead a day is looked for when staff set no booking window. */
	public const SEARCH_DAYS = 366;

	public const MAX_PREPARATION_DAYS = 60;

	public const MAX_CAPACITY = 100000;

	public const MAX_CLOSURES = 100;

	/**
	 * @param array<string, array{0: string, 1: string}|null>|null        $weekly   Opening and closing time (H:i) per DAYS key, null for a closed day. All seven days or null.
	 * @param list<array{from: string, to: string, note: string}>         $closures Closed calendar days (Y-m-d), both ends included.
	 * @param list<string>                                                $holidays Days (Y-m-d) the shop's holiday list closes. Never saved with the schedule.
	 */
	public function __construct(
		public readonly int $location_id,
		public readonly ?string $timezone = null,
		public readonly ?array $weekly = null,
		public readonly array $closures = [],
		public readonly ?int $daily_capacity = null,
		public readonly ?int $preparation_days = null,
		public readonly ?int $booking_window_days = null,
		private readonly array $holidays = []
	) {
		if ( $location_id < 1 ) {
			throw new \InvalidArgumentException( 'A pickup schedule needs a pickup location.' );
		}
		if ( null !== $timezone && ! in_array( $timezone, \DateTimeZone::listIdentifiers(), true ) ) {
			throw new \InvalidArgumentException( 'Unknown pickup time zone.' );
		}
		if ( null !== $weekly ) {
			if ( self::DAYS !== array_keys( $weekly ) ) {
				throw new \InvalidArgumentException( 'Weekly pickup hours must name all seven days in order.' );
			}
			foreach ( $weekly as $hours ) {
				if ( null !== $hours && ! ( self::is_time( $hours[0] ?? null ) && self::is_time( $hours[1] ?? null ) && $hours[0] < $hours[1] ) ) {
					throw new \InvalidArgumentException( 'Invalid pickup opening hours.' );
				}
			}
		}
		if ( count( $closures ) > self::MAX_CLOSURES ) {
			throw new \InvalidArgumentException( 'Too many pickup closures.' );
		}
		foreach ( $closures as $closure ) {
			if ( ! self::is_date( $closure['from'] ?? null ) || ! self::is_date( $closure['to'] ?? null ) || $closure['from'] > $closure['to'] ) {
				throw new \InvalidArgumentException( 'Invalid pickup closure.' );
			}
		}
		self::assert_range( $daily_capacity, 1, self::MAX_CAPACITY );
		self::assert_range( $preparation_days, 0, self::MAX_PREPARATION_DAYS );
		self::assert_range( $booking_window_days, 1, self::SEARCH_DAYS );
		if ( null !== $daily_capacity && null === $preparation_days ) {
			throw new \InvalidArgumentException( 'A daily capacity needs the preparation days, so each order counts on the right day.' );
		}
	}

	/** True when staff have set nothing that changes how the location works. */
	public function is_empty(): bool {
		return null === $this->weekly && [] === $this->closures && null === $this->daily_capacity && null === $this->preparation_days && null === $this->booking_window_days;
	}

	/** @param list<string> $holidays */
	public function with_holidays( array $holidays ): self {
		return new self( $this->location_id, $this->timezone, $this->weekly, $this->closures, $this->daily_capacity, $this->preparation_days, $this->booking_window_days, $holidays );
	}

	public function zone( \DateTimeZone $site ): \DateTimeZone {
		return null === $this->timezone ? $site : new \DateTimeZone( $this->timezone );
	}

	/**
	 * @return array{0: string|null, 1: string|null}|null Opening and closing time (null when unknown), or null when closed.
	 */
	public function hours_on( string $date ): ?array {
		if ( in_array( $date, $this->holidays, true ) ) {
			return null;
		}
		foreach ( $this->closures as $closure ) {
			if ( $closure['from'] <= $date && $date <= $closure['to'] ) {
				return null;
			}
		}
		if ( null === $this->weekly ) {
			return [ null, null ];
		}

		return $this->weekly[ self::DAYS[ (int) ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->format( 'N' ) - 1 ] ];
	}

	/**
	 * The days an order placed now could be collected, earliest first, before capacity.
	 *
	 * Preparation starts today when the location is still open today, else on its next open day, and
	 * takes the given number of open days.
	 *
	 * @return \Generator<string, array{0: string|null, 1: string|null}> Hours keyed by Y-m-d.
	 */
	public function collection_days( \DateTimeImmutable $now, \DateTimeZone $site ): \Generator {
		$local     = $now->setTimezone( $this->zone( $site ) );
		$day       = new \DateTimeImmutable( $local->format( 'Y-m-d' ), new \DateTimeZone( 'UTC' ) );
		$last      = $this->booking_window_days ?? self::SEARCH_DAYS;
		$preparing = $this->preparation_days ?? 0;

		for ( $ahead = 0; $ahead <= $last; ++$ahead, $day = $day->modify( '+1 day' ) ) {
			$date  = $day->format( 'Y-m-d' );
			$hours = $this->hours_on( $date );
			if ( null === $hours || ( 0 === $ahead && null !== $hours[1] && $local->format( 'H:i' ) >= $hours[1] ) ) {
				continue;
			}
			if ( $preparing > 0 ) {
				--$preparing;
				continue;
			}
			yield $date => $hours;
		}
	}

	public static function is_time( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value );
	}

	public static function is_date( mixed $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value ) ) {
			return false;
		}

		return checkdate( (int) substr( $value, 5, 2 ), (int) substr( $value, 8, 2 ), (int) substr( $value, 0, 4 ) );
	}

	private static function assert_range( ?int $value, int $min, int $max ): void {
		if ( null !== $value && ( $value < $min || $value > $max ) ) {
			throw new \InvalidArgumentException( 'A pickup schedule number is out of range.' );
		}
	}
}
