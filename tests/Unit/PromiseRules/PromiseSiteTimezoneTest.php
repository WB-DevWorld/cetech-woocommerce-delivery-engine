<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\PromiseSiteTimezone;
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;
use PHPUnit\Framework\TestCase;

/** The WordPress site time zone as an IANA name the promise engine accepts. */
final class PromiseSiteTimezoneTest extends TestCase {

	public function test_city_zones_are_kept_and_zero_offsets_are_utc(): void {
		foreach ( [ 'Europe/London', 'Africa/Accra', 'America/New_York', 'UTC' ] as $zone ) { self::assertSame( $zone, PromiseSiteTimezone::normalize( $zone ) ); }
		foreach ( [ '+00:00', '-00:00', '+0000', '+00', 'Z', 'GMT', 'utc', ' +00:00 ' ] as $zero ) { self::assertSame( 'UTC', PromiseSiteTimezone::normalize( $zero ), $zero ); }
	}

	public function test_whole_hour_offsets_use_the_inverted_etc_zones(): void {
		self::assertSame( 'Etc/GMT-3', PromiseSiteTimezone::normalize( '+03:00' ) );
		self::assertSame( 'Etc/GMT+5', PromiseSiteTimezone::normalize( '-05:00' ) );
		self::assertSame( 'Etc/GMT-14', PromiseSiteTimezone::normalize( '+1400' ) );
		// The Etc zone keeps the offset: 10:00 UTC is 13:00 at +03:00.
		$local = ( new \DateTimeImmutable( '2026-11-30 10:00:00', new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( PromiseSiteTimezone::normalize( '+03:00' ) ) );
		self::assertSame( '13:00', $local->format( 'H:i' ) );
	}

	public function test_offsets_the_engine_cannot_use_are_refused_with_staff_guidance(): void {
		foreach ( [ '+05:30', '-03:30', '+15:00', 'Not/AZone', '' ] as $zone ) {
			try {
				PromiseSiteTimezone::normalize( $zone );
				self::fail( 'Accepted ' . $zone );
			} catch ( \InvalidArgumentException $error ) {
				self::assertStringContainsString( 'Settings', $error->getMessage(), $zone );
			}
		}
	}

	public function test_without_wordpress_the_site_zone_is_utc_and_the_runtime_names_the_same_zone(): void {
		self::assertSame( 'UTC', PromiseSiteTimezone::site()?->getName() );
		self::assertSame( NativePromiseRuntimeCapture::native_facts( 'UTC' ), NativePromiseRuntimeCapture::native_facts() );
	}
}
