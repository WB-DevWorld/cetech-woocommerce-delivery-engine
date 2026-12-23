<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Bulk\Portability;

use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;

/**
 * A pickup schedule as a row of a configuration package. The Pickup Location is named by its
 * code, and "not set" stays null, so it is never imported as closed, full or zero.
 */
final class PortablePickupSchedule {

	private const MAX_NOTE = 200;

	/** @return array<string, mixed> */
	public static function row( PickupSchedule $schedule ): array {
		return [
			'timezone'            => $schedule->timezone,
			'weekly_hours'        => $schedule->weekly,
			'closures'            => $schedule->closures,
			'daily_capacity'      => $schedule->daily_capacity,
			'preparation_days'    => $schedule->preparation_days,
			'booking_window_days' => $schedule->booking_window_days,
		];
	}

	/**
	 * @param array<string, mixed> $row
	 * @throws \InvalidArgumentException When a value is wrong; the message can be shown to staff.
	 */
	public static function schedule( int $location_id, array $row ): PickupSchedule {
		$timezone = $row['timezone'] ?? null;
		if ( null !== $timezone && ! is_string( $timezone ) ) {
			throw new \InvalidArgumentException( 'Unknown pickup time zone.' );
		}

		return new PickupSchedule(
			$location_id,
			$timezone,
			self::weekly( $row['weekly_hours'] ?? null ),
			self::closures( $row['closures'] ?? [] ),
			self::number( $row, 'daily_capacity' ),
			self::number( $row, 'preparation_days' ),
			self::number( $row, 'booking_window_days' )
		);
	}

	/** @return array<string, array{0: mixed, 1: mixed}|null>|null */
	private static function weekly( mixed $value ): ?array {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_array( $value ) || 7 !== count( $value ) || [] !== array_diff_key( array_flip( PickupSchedule::DAYS ), $value ) ) {
			throw new \InvalidArgumentException( 'Weekly pickup hours must name all seven days.' );
		}
		$weekly = [];
		foreach ( PickupSchedule::DAYS as $day ) {
			$hours = $value[ $day ];
			if ( null !== $hours && ( ! is_array( $hours ) || [ 0, 1 ] !== array_keys( $hours ) ) ) {
				throw new \InvalidArgumentException( 'Each day needs one opening and one closing time, or null when closed.' );
			}
			$weekly[ $day ] = $hours;
		}

		return $weekly;
	}

	/** @return list<array{from: mixed, to: mixed, note: string}> */
	private static function closures( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			throw new \InvalidArgumentException( 'Invalid pickup closure.' );
		}
		$closures = [];
		foreach ( $value as $closure ) {
			$note = is_array( $closure ) ? ( $closure['note'] ?? '' ) : null;
			if ( ! is_string( $note ) ) {
				throw new \InvalidArgumentException( 'Invalid pickup closure.' );
			}
			$closures[] = [
				'from' => $closure['from'] ?? null,
				'to'   => $closure['to'] ?? null,
				'note' => mb_substr( sanitize_text_field( $note ), 0, self::MAX_NOTE ),
			];
		}

		return $closures;
	}

	/** @param array<string, mixed> $row */
	private static function number( array $row, string $key ): ?int {
		$value = $row[ $key ] ?? null;
		if ( null !== $value && ! is_int( $value ) ) {
			throw new \InvalidArgumentException( sprintf( 'The value of %s must be a whole number or null.', $key ) );
		}

		return $value;
	}
}
