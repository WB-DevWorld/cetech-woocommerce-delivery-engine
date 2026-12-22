<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Pickup;

/**
 * Whether a customer may choose a Pickup Location now, and the collection day they would get.
 */
final class PickupAvailability {

	public const OPEN   = 'open';
	public const FULL   = 'full';
	public const CLOSED = 'closed';

	private function __construct( public readonly string $state, public readonly ?PickupCollectionDay $day ) {
	}

	public function can_choose(): bool {
		return self::OPEN === $this->state;
	}

	/** Nothing is known that would stop a customer, and no day can be stated. */
	public static function unknown(): self {
		return new self( self::OPEN, null );
	}

	/**
	 * @param array<string, int> $booked    Orders already holding each day, keyed by Y-m-d.
	 * @param string|null        $preferred The day the customer was shown; kept when it is still possible.
	 */
	public static function decide( ?PickupSchedule $schedule, array $booked, \DateTimeImmutable $now, \DateTimeZone $site, ?string $preferred = null ): self {
		if ( null === $schedule ) {
			return self::unknown();
		}

		$any   = false;
		$first = null;
		foreach ( $schedule->collection_days( $now, $site ) as $date => $hours ) {
			if ( null === $schedule->preparation_days ) {
				return self::unknown();
			}
			$any = true;
			if ( null !== $schedule->daily_capacity && ( $booked[ $date ] ?? 0 ) >= $schedule->daily_capacity ) {
				continue;
			}
			if ( null === $first || $date === $preferred ) {
				$first = new PickupCollectionDay( $date, $schedule->zone( $site )->getName(), $hours[0], $hours[1] );
			}
			if ( null === $preferred || $date >= $preferred ) {
				break;
			}
		}

		return null !== $first ? new self( self::OPEN, $first ) : new self( $any ? self::FULL : self::CLOSED, null );
	}
}
