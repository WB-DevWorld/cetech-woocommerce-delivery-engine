<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

/**
 * The WordPress site time zone as an IANA name the promise engine accepts (lead's decision).
 *
 * WordPress may store a fixed offset (staging stores `+00:00`), which is not an IANA name, and
 * the engine's calendars and policies accept IANA names only (PromiseShape::timezone()).
 *
 * - An IANA name (for example `Europe/London`) is kept.
 * - `+00:00`, `-00:00`, `UTC`, `Z` and `GMT` become `UTC`.
 * - Another whole-hour offset becomes `Etc/GMT∓N`, with the sign inverted as IANA defines it
 *   (`+03:00` is `Etc/GMT-3`, `-05:00` is `Etc/GMT+5`).
 * - A non-whole-hour offset (for example `+05:30`) is refused: staff choose a city time zone in
 *   WordPress Settings → General.
 */
final class PromiseSiteTimezone {

	/** @throws \InvalidArgumentException With a staff-facing message. */
	public static function normalize( string $zone ): string {
		$zone = trim( $zone );
		if ( in_array( strtoupper( $zone ), [ 'UTC', 'Z', 'GMT', '+00:00', '-00:00', '+0000', '-0000', '+00', '-00' ], true ) ) { return 'UTC'; }
		if ( 1 === preg_match( '/\A([+-])([0-9]{2}):?([0-9]{2})\z/D', $zone, $match ) ) {
			$hours = (int) $match[2]; $minutes = (int) $match[3];
			if ( 0 !== $minutes || $hours > 14 ) { throw new \InvalidArgumentException( self::message() ); }
			if ( 0 === $hours ) { return 'UTC'; }
			// IANA's Etc zones invert the sign: UTC+3 is Etc/GMT-3.
			return 'Etc/GMT' . ( '+' === $match[1] ? '-' : '+' ) . $hours;
		}
		if ( '' !== $zone && in_array( $zone, \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ), true ) ) { return $zone; }

		throw new \InvalidArgumentException( self::message() );
	}

	/** The normalized site zone; null when WordPress stores a zone the engine cannot use. */
	public static function site(): ?\DateTimeZone {
		try {
			$raw = function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : 'UTC';
			return new \DateTimeZone( self::normalize( $raw ) );
		} catch ( \Throwable ) {
			return null;
		}
	}

	public static function message(): string {
		$text = 'The site time zone is a fixed offset that promised dates cannot use. Choose a city time zone (for example Europe/London) in WordPress Settings → General.';
		return function_exists( '__' ) ? __( 'The site time zone is a fixed offset that promised dates cannot use. Choose a city time zone (for example Europe/London) in WordPress Settings → General.', 'cetech-woocommerce-delivery-engine' ) : $text;
	}
}
