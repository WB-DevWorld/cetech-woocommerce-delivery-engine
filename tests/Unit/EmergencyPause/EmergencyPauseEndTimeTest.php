<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseEndTime;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseInvalidInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Decision 4: an optional end time in the site time zone; past or invalid times are refused. */
final class EmergencyPauseEndTimeTest extends TestCase {

	private const NOW = 1800000000; // 2027-01-15 08:00:00 UTC.

	public function test_empty_means_no_end_time(): void {
		$utc = new \DateTimeZone( 'UTC' );
		self::assertNull( EmergencyPauseEndTime::parse( null, $utc, self::NOW ) );
		self::assertNull( EmergencyPauseEndTime::parse( '', $utc, self::NOW ) );
		self::assertNull( EmergencyPauseEndTime::parse( '   ', $utc, self::NOW ) );
	}

	public function test_the_local_time_is_read_in_the_site_time_zone(): void {
		$utc   = EmergencyPauseEndTime::parse( '2027-01-15T10:30', new \DateTimeZone( 'UTC' ), self::NOW );
		$accra = EmergencyPauseEndTime::parse( '2027-01-15T10:30', new \DateTimeZone( 'Africa/Accra' ), self::NOW );
		$tokyo = EmergencyPauseEndTime::parse( '2027-01-15T19:30', new \DateTimeZone( 'Asia/Tokyo' ), self::NOW );
		$plus  = EmergencyPauseEndTime::parse( '2027-01-15T11:30', new \DateTimeZone( '+01:00' ), self::NOW );
		self::assertSame( self::NOW + 9000, $utc );
		self::assertSame( $utc, $accra, 'Accra is UTC+0.' );
		self::assertSame( $utc, $tokyo, '19:30 in Tokyo is 10:30 UTC.' );
		self::assertSame( $utc, $plus );
	}

	public function test_seconds_and_a_space_separator_are_accepted(): void {
		$utc = new \DateTimeZone( 'UTC' );
		self::assertSame( self::NOW + 3600, EmergencyPauseEndTime::parse( '2027-01-15T09:00:00', $utc, self::NOW ) );
		self::assertSame( self::NOW + 3600, EmergencyPauseEndTime::parse( '2027-01-15 09:00', $utc, self::NOW ) );
	}

	public function test_now_and_the_past_are_refused(): void {
		foreach ( [ '2027-01-15T08:00', '2027-01-15T07:59', '2026-12-31T23:00' ] as $value ) {
			try {
				EmergencyPauseEndTime::parse( $value, new \DateTimeZone( 'UTC' ), self::NOW );
				self::fail( $value . ' must be refused.' );
			} catch ( EmergencyPauseInvalidInput $error ) {
				self::assertSame( 'end_time_past', $error->field_code );
			}
		}
	}

	#[DataProvider( 'invalid' )]
	public function test_invalid_times_are_refused( mixed $value, string $zone ): void {
		try {
			EmergencyPauseEndTime::parse( $value, new \DateTimeZone( $zone ), self::NOW );
			self::fail( 'The end time must be refused.' );
		} catch ( EmergencyPauseInvalidInput $error ) {
			self::assertSame( 'end_time_invalid', $error->field_code );
		}
	}

	/** @return array<string, array{0: mixed, 1: string}> */
	public static function invalid(): array {
		return [
			'words'              => [ 'tomorrow', 'UTC' ],
			'month 13'           => [ '2027-13-01T10:00', 'UTC' ],
			'30 February'        => [ '2027-02-30T10:00', 'UTC' ],
			'hour 25'            => [ '2027-01-16T25:00', 'UTC' ],
			'date only'          => [ '2027-01-16', 'UTC' ],
			'timestamp'          => [ '1800003600', 'UTC' ],
			'with zone suffix'   => [ '2027-01-16T10:00Z', 'UTC' ],
			'array'              => [ [ '2027-01-16T10:00' ], 'UTC' ],
			'too long'           => [ str_repeat( '2', 40 ), 'UTC' ],
			// 01:30 does not exist in London on 28 March 2027: the clocks go from 01:00 to 02:00.
			'skipped local time' => [ '2027-03-28T01:30', 'Europe/London' ],
		];
	}

	public function test_a_stored_end_time_is_shown_again_in_the_site_time_zone(): void {
		$tz = new \DateTimeZone( 'Asia/Tokyo' );
		$ts = EmergencyPauseEndTime::parse( '2027-01-15T18:30', $tz, self::NOW );
		self::assertSame( '2027-01-15T18:30', EmergencyPauseEndTime::to_input( (int) $ts, $tz ) );
	}
}
