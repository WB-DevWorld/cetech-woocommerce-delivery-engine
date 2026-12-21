<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\ServicePromise\Calculation;

use CetechDeliveryEngine\Application\ServicePromise\Calculation\{DeterministicPromiseCalculator, PromiseCalculationRuntime, PromiseRuntimeIdentity};
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;
use CetechDeliveryEngine\Tests\Support\ServicePromise\Calculation\CalculationFixture as F;
use PHPUnit\Framework\TestCase;

/** Cheap, file-independent runtime identity (lane L2a deliverable 1, format 3 after the #208 review). */
final class PromiseRuntimeIdentityTest extends TestCase {
	private static function facts( string $version = '2025.2', string $zone = 'Europe/London', ?string $transitions = null ): array {
		return [ 'timezone_version' => $version, 'site_zone' => $zone, 'transitions' => $transitions ?? PromiseRuntimeIdentity::transition_digest( PromiseRuntimeIdentity::zones( $version, $zone ) ) ];
	}

	public function test_identity_is_the_same_across_two_captures(): void {
		self::assertSame( ( new NativePromiseRuntimeCapture() )->capture(), ( new NativePromiseRuntimeCapture() )->capture() );
		self::assertSame( PromiseRuntimeIdentity::derive( self::facts() ), PromiseRuntimeIdentity::derive( self::facts() ) );
		self::assertSame( NativePromiseRuntimeCapture::native_facts( 'Europe/London' ), NativePromiseRuntimeCapture::native_facts( 'Europe/London' ) );
	}

	public function test_a_thousand_captures_read_the_host_once_and_stay_cheap(): void {
		$reads = 0;
		$capture = new NativePromiseRuntimeCapture( static function () use ( &$reads ): array { ++$reads; return NativePromiseRuntimeCapture::native_facts(); } );
		$first = $capture->capture();
		for ( $i = 0; $i < 1000; ++$i ) { self::assertSame( $first, $capture->capture() ); }
		self::assertSame( 1, $reads );

		$native = new NativePromiseRuntimeCapture(); $native->capture();
		$started = hrtime( true );
		for ( $i = 0; $i < 1000; ++$i ) { $native->capture(); ( new NativePromiseRuntimeCapture() )->capture(); }
		self::assertLessThan( 50.0, ( hrtime( true ) - $started ) / 1e6 );
	}

	public function test_identity_differs_when_the_timezone_data_or_site_zone_differs(): void {
		$base = PromiseRuntimeIdentity::derive( self::facts() );
		foreach ( [ self::facts( '2025.3' ), self::facts( '0.system' ), self::facts( '2025.2', 'America/New_York' ), self::facts( '2025.2', 'Europe/London', hash( 'sha256', 'other transitions' ) ) ] as $other ) {
			self::assertNotSame( $base['digest'], PromiseRuntimeIdentity::derive( $other )['digest'] );
		}
		self::assertNotSame( $base['runtime_id'], PromiseRuntimeIdentity::derive( self::facts( '2025.3' ) )['runtime_id'] );
		self::assertNotSame( $base['runtime_id'], PromiseRuntimeIdentity::derive( self::facts( '2025.2', 'America/New_York' ) )['runtime_id'] );
	}

	public function test_the_site_zone_is_always_covered_and_system_tzdata_adds_the_probe_set(): void {
		self::assertSame( [ 'Asia/Manila' ], PromiseRuntimeIdentity::zones( '2025.2', 'Asia/Manila' ) );
		self::assertSame( [ 'Asia/Manila', ...PromiseRuntimeIdentity::PROBE_ZONES ], PromiseRuntimeIdentity::zones( '0.system', 'Asia/Manila' ) );
		self::assertSame( 'UTC', PromiseRuntimeIdentity::zones( '0.system', 'UTC' )[0] ); self::assertCount( count( PromiseRuntimeIdentity::PROBE_ZONES ), PromiseRuntimeIdentity::zones( '0.system', 'UTC' ) );
		self::assertNotSame( PromiseRuntimeIdentity::transition_digest( [ 'UTC' ] ), PromiseRuntimeIdentity::transition_digest( [ 'Europe/London' ] ) );
		// Offset zones (staging is +00:00) and unknown names are deterministic too.
		self::assertSame( PromiseRuntimeIdentity::transition_digest( [ '+00:00' ] ), PromiseRuntimeIdentity::transition_digest( [ '+00:00' ] ) );
		self::assertNotSame( PromiseRuntimeIdentity::transition_digest( [ '+00:00' ] ), PromiseRuntimeIdentity::transition_digest( [ 'Not/AZone' ] ) );
	}

	public function test_identity_names_tzdata_and_calculation_format_but_not_the_php_build(): void {
		$identity = PromiseRuntimeIdentity::derive( self::facts( '0.system' ) );
		self::assertSame( '0.system', $identity['timezone_data_version'] );
		self::assertMatchesRegularExpression( '/\Atz-0\.system-z[a-f0-9]{12}-c' . PromiseRuntimeIdentity::CALCULATION_FORMAT . '\z/', $identity['runtime_id'] );
		self::assertStringNotContainsString( (string) PHP_VERSION_ID, $identity['runtime_id'] ); self::assertStringNotContainsString( PHP_SAPI, $identity['runtime_id'] );
	}

	public function test_identity_is_unchanged_when_the_tzdata_files_are_unreadable(): void {
		// Two separate PHP processes on this host: one with open_basedir hiding /usr/share/zoneinfo
		// (everything outside the repository and the temp folder), one without.
		$root = dirname( __DIR__, 4 );
		$code = 'require ' . var_export( $root . '/vendor/autoload.php', true ) . '; echo json_encode( ( new ' . NativePromiseRuntimeCapture::class . '() )->capture() );';
		$run = static function ( array $ini ) use ( $code ): string {
			$args = [ PHP_BINARY, '-d', 'display_errors=stderr' ]; foreach ( $ini as $name => $value ) { $args[] = '-d'; $args[] = $name . '=' . $value; }
			$args[] = '-r'; $args[] = $code;
			$process = proc_open( $args, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
			if ( ! is_resource( $process ) ) { return ''; }
			$out = stream_get_contents( $pipes[1] ); stream_get_contents( $pipes[2] ); fclose( $pipes[1] ); fclose( $pipes[2] ); proc_close( $process );
			return (string) $out;
		};
		$open = $run( [] );
		$hidden = $run( [ 'open_basedir' => $root . PATH_SEPARATOR . sys_get_temp_dir() ] );
		self::assertNotSame( '', $open ); self::assertSame( $open, $hidden );
		self::assertSame( json_encode( PromiseRuntimeIdentity::derive( NativePromiseRuntimeCapture::native_facts( 'UTC' ) ) ), $open );
	}

	public function test_this_host_never_refuses_even_without_proc(): void {
		$identity = ( new NativePromiseRuntimeCapture() )->capture();
		self::assertSame( timezone_version_get(), $identity['timezone_data_version'] );
		self::assertTrue( ( new PromiseCalculationRuntime( $identity ) )->matches( $identity ) );
	}

	public function test_matches_is_exact_and_refuses_malformed_or_earlier_format_runtime(): void {
		$current = PromiseRuntimeIdentity::derive( self::facts( timezone_version_get() ) ); $runtime = new PromiseCalculationRuntime( $current );
		self::assertTrue( $runtime->matches( $current ) );
		self::assertFalse( $runtime->matches( [ 'timezone_data_version' => $current['timezone_data_version'] ] ) );
		self::assertFalse( $runtime->matches( $current + [ 'extra' => 'x' ] ) );
		foreach ( [ 'php-80300-' . str_repeat( 'a', 24 ), 'tz-2025.2-c1', 'tz-0.system-2025b-c1' ] as $older ) {
			self::assertFalse( $runtime->matches( [ 'timezone_data_version' => $current['timezone_data_version'], 'runtime_id' => $older, 'digest' => hash( 'sha256', $older ) ] ), $older );
		}
	}

	public function test_an_input_captured_in_one_process_calculates_in_another_with_the_same_host_facts(): void {
		$checkout = ( new NativePromiseRuntimeCapture( static fn(): array => self::facts( timezone_version_get() ) ) )->capture();
		$cron = ( new NativePromiseRuntimeCapture( static fn(): array => self::facts( timezone_version_get() ) ) )->capture();
		$facts = F::input()->private_facts(); $facts['runtime'] = $checkout;
		$input = \CetechDeliveryEngine\Domain\ServicePromise\PromiseInput::from_array( $facts );
		self::assertSame( 'absolute_window', ( new DeterministicPromiseCalculator( $cron ) )->calculate( $input, [] )->state() );
		$moved = ( new NativePromiseRuntimeCapture( static fn(): array => self::facts( timezone_version_get(), 'Asia/Tokyo' ) ) )->capture();
		self::assertSame( [ 'source_changed' ], ( new DeterministicPromiseCalculator( $moved ) )->calculate( $input, [] )->private_facts()['reason_codes'] );
	}

	public function test_malformed_facts_refuse(): void {
		foreach ( [ self::facts( '' ), self::facts( '2025.2', '' ), self::facts( '2025.2', 'UTC', 'not-a-digest' ), [ 'timezone_version' => '2025.2' ] ] as $bad ) {
			try { PromiseRuntimeIdentity::derive( $bad ); self::fail( 'Malformed runtime facts escaped.' ); } catch ( \InvalidArgumentException ) { self::addToAssertionCount( 1 ); }
		}
	}
}
