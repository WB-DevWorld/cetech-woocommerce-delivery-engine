<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;

/**
 * How long the store keeps a pickup that is ready for collection.
 *
 * The days count from the last time staff recorded "Ready for collection", or agreed to keep the
 * goods longer. That agreement is a note in the history that names the same status. The customer has the
 * whole last day, in the site's time zone. Nothing is cancelled when it passes; staff are told.
 */
final class CollectionHold {

	public const DAYS = 7;

	/**
	 * Pickups made ready before this moment have passed their last day.
	 */
	public static function overdue_before( ?\DateTimeImmutable $now = null ): string {
		return ( $now ?? new \DateTimeImmutable( 'now' ) )
			->setTimezone( ShipmentDispatchDate::site_timezone() )
			->setTime( 0, 0 )
			->modify( '-' . self::DAYS . ' days' )
			->setTimezone( new \DateTimeZone( 'UTC' ) )
			->format( 'Y-m-d H:i:s' );
	}

	/**
	 * The last day the store keeps the goods, in the site's date format. Empty when the
	 * record's history does not say when they became ready.
	 *
	 * @param list<ShipmentEvent> $events Oldest first.
	 */
	public static function last_day( array $events ): string {
		return ShipmentDispatchDate::to_display( self::last_moment( $events ) );
	}

	/**
	 * The same day as `Y-m-d`, for other systems.
	 *
	 * @param list<ShipmentEvent> $events Oldest first.
	 */
	public static function last_date( array $events ): ?string {
		$date = ShipmentDispatchDate::to_staff_date( self::last_moment( $events ) );

		return '' === $date ? null : $date;
	}

	/** @param list<ShipmentEvent> $events */
	private static function last_moment( array $events ): ?string {
		foreach ( array_reverse( $events ) as $event ) {
			if ( ShipmentStatus::ReadyForCollection !== $event->to_status ) {
				continue;
			}

			$ready = new \DateTimeImmutable( $event->event_at, new \DateTimeZone( 'UTC' ) );

			return $ready->setTimezone( ShipmentDispatchDate::site_timezone() )
				->modify( '+' . self::DAYS . ' days' )
				->setTimezone( new \DateTimeZone( 'UTC' ) )
				->format( 'Y-m-d H:i:s' );
		}

		return null;
	}
}
