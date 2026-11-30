<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\EmergencyPause;

/**
 * Frank's decision 4: an optional end time, entered and shown in the site time zone.
 *
 * The staff form uses a `datetime-local` field, so the accepted input is `YYYY-MM-DDTHH:MM`
 * (seconds and a space separator are also accepted). An empty value means "no end time".
 * The value must name a real local time and lie in the future.
 */
final class EmergencyPauseEndTime {

	private const FORMATS = [ 'Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s' ];

	/**
	 * @return int|null The end time as a Unix timestamp, or null when no end time was given.
	 * @throws EmergencyPauseInvalidInput
	 */
	public static function parse( mixed $input, \DateTimeZone $timezone, int $now ): ?int {
		if ( null === $input ) {
			return null;
		}
		if ( ! is_string( $input ) || strlen( $input ) > 32 ) {
			throw new EmergencyPauseInvalidInput( 'end_time_invalid' );
		}
		$value = trim( $input );
		if ( '' === $value ) {
			return null;
		}
		foreach ( self::FORMATS as $format ) {
			$time = \DateTimeImmutable::createFromFormat( '!' . $format, $value, $timezone );
			// The round trip refuses overflowing dates and local times skipped by a clock change.
			if ( $time instanceof \DateTimeImmutable && $time->format( $format ) === $value ) {
				$timestamp = $time->getTimestamp();
				if ( $timestamp <= $now ) {
					throw new EmergencyPauseInvalidInput( 'end_time_past' );
				}

				return $timestamp;
			}
		}

		throw new EmergencyPauseInvalidInput( 'end_time_invalid' );
	}

	/** The value a `datetime-local` field needs to show a stored end time again. */
	public static function to_input( int $timestamp, \DateTimeZone $timezone ): string {
		return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( 'Y-m-d\TH:i' );
	}
}
