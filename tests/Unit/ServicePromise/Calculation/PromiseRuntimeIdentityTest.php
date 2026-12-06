<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\ServicePromise\Calculation;

use CetechDeliveryEngine\Application\ServicePromise\Calculation\{DeterministicPromiseCalculator, PromiseCalculationRuntime, PromiseRuntimeIdentity};
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;
use CetechDeliveryEngine\Tests\Support\ServicePromise\Calculation\CalculationFixture as F;
use PHPUnit\Framework\TestCase;

/** Cheap runtime identity (lane L2a deliverable 1). */
final class PromiseRuntimeIdentityTest extends TestCase {
	private static function facts( string $version = '2025.2', ?string $release = null, ?string $transitions = null ): array {
		return [ 'timezone_version' => $version, 'system_release' => $release, 'transitions' => $transitions ];
	}

	public function test_identity_is_the_same_across_two_captures(): void {
		self::assertSame( ( new NativePromiseRuntimeCapture() )->capture(), ( new NativePromiseRuntimeCapture() )->capture() );
		self::assertSame( PromiseRuntimeIdentity::derive( self::facts() ), PromiseRuntimeIdentity::derive( self::facts() ) );
		$reader = static fn(): array => self::facts( '0.system', '2025b' );
		self::assertSame( ( new NativePromiseRuntimeCapture( $reader ) )->capture(), ( new NativePromiseRuntimeCapture( $reader ) )->capture() );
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
		// 2,000 memo hits; the old attestation hashed the PHP binary on every one of them.
		self::assertLessThan( 50.0, ( hrtime( true ) - $started ) / 1e6 );
	}

	public function test_identity_differs_when_the_timezone_data_differs(): void {
		$base = PromiseRuntimeIdentity::derive( self::facts( '2025.2' ) );
		foreach ( [ self::facts( '2025.3' ), self::facts( '0.system', '2025b' ), self::facts( '0.system', '2025c' ), self::facts( '0.system', null, hash( 'sha256', 'transitions-a' ) ) ] as $other ) {
			$identity = PromiseRuntimeIdentity::derive( $other );
			self::assertNotSame( $base['digest'], $identity['digest'] ); self::assertNotSame( $base['runtime_id'], $identity['runtime_id'] );
		}
		self::assertNotSame( PromiseRuntimeIdentity::derive( self::facts( '0.system', null, hash( 'sha256', 'a' ) ) )['digest'], PromiseRuntimeIdentity::derive( self::facts( '0.system', null, hash( 'sha256', 'b' ) ) )['digest'] );
		self::assertNotSame( PromiseRuntimeIdentity::derive( self::facts( '2025.2' ) ), ( new NativePromiseRuntimeCapture( static fn(): array => self::facts( '2025.3' ) ) )->capture() );
	}

	public function test_identity_names_tzdata_and_calculation_format_but_not_the_php_build(): void {
		$identity = PromiseRuntimeIdentity::derive( self::facts( '0.system', '2025b' ) );
		self::assertSame( '0.system', $identity['timezone_data_version'] ); self::assertSame( 'tz-0.system-2025b-c' . PromiseRuntimeIdentity::CALCULATION_FORMAT, $identity['runtime_id'] );
		self::assertSame( 'tz-2025.2-c1', PromiseRuntimeIdentity::derive( self::facts() )['runtime_id'] );
		self::assertStringNotContainsString( (string) PHP_VERSION_ID, $identity['runtime_id'] ); self::assertStringNotContainsString( PHP_SAPI, $identity['runtime_id'] );
		self::assertFalse( PromiseRuntimeIdentity::is_transition_fingerprint( $identity ) );
	}

	public function test_hidden_system_database_gives_an_explicit_weaker_identity_instead_of_refusing(): void {
		$missing = dirname( __DIR__, 3 ) . '/Support/does-not-exist/tzdata.zi';
		self::assertNull( NativePromiseRuntimeCapture::system_release( [ $missing, '/proc/self/maps-not-here' ] ) );
		$weak = PromiseRuntimeIdentity::derive( self::facts( '0.system', null, PromiseRuntimeIdentity::transition_digest() ) );
		self::assertTrue( PromiseRuntimeIdentity::is_transition_fingerprint( $weak ) );
		self::assertMatchesRegularExpression( '/\Atz-0\.system-tr[a-f0-9]{12}-c1\z/', $weak['runtime_id'] );
		self::assertSame( PromiseRuntimeIdentity::transition_digest(), PromiseRuntimeIdentity::transition_digest() );
		self::assertNotSame( PromiseRuntimeIdentity::transition_digest( [ 'UTC' ] ), PromiseRuntimeIdentity::transition_digest( [ 'Europe/London' ] ) );
	}

	public function test_release_file_line_shapes(): void {
		$dir = sys_get_temp_dir() . '/cetech-l2a-' . bin2hex( random_bytes( 4 ) ); mkdir( $dir );
		try {
			file_put_contents( $dir . '/tzdata.zi', "# version 2025b\n# Rule ..." ); file_put_contents( $dir . '/VERSION', "2024a\n" ); file_put_contents( $dir . '/bad', "version: latest\n" );
			self::assertSame( '2025b', NativePromiseRuntimeCapture::system_release( [ $dir . '/tzdata.zi' ] ) );
			self::assertSame( '2024a', NativePromiseRuntimeCapture::system_release( [ $dir . '/bad', $dir . '/VERSION' ] ) );
			self::assertNull( NativePromiseRuntimeCapture::system_release( [ $dir . '/bad' ] ) );
		} finally { foreach ( glob( $dir . '/*' ) ?: [] as $file ) { unlink( $file ); } rmdir( $dir ); }
	}

	public function test_this_host_never_refuses_even_without_proc(): void {
		$identity = ( new NativePromiseRuntimeCapture() )->capture();
		self::assertSame( timezone_version_get(), $identity['timezone_data_version'] );
		self::assertTrue( ( new PromiseCalculationRuntime( $identity ) )->matches( $identity ) );
	}

	public function test_matches_is_exact_and_refuses_malformed_or_legacy_runtime(): void {
		$current = PromiseRuntimeIdentity::derive( self::facts( timezone_version_get() ) ); $runtime = new PromiseCalculationRuntime( $current );
		self::assertTrue( $runtime->matches( $current ) );
		self::assertFalse( $runtime->matches( [ 'timezone_data_version' => $current['timezone_data_version'] ] ) );
		self::assertFalse( $runtime->matches( $current + [ 'extra' => 'x' ] ) );
		self::assertFalse( $runtime->matches( [ 'timezone_data_version' => $current['timezone_data_version'], 'runtime_id' => 'php-80300-' . str_repeat( 'a', 24 ), 'digest' => hash( 'sha256', 'v1' ) ] ) );
		$other = new PromiseCalculationRuntime( PromiseRuntimeIdentity::derive( self::facts( timezone_version_get() . '.other' ) ) );
		self::assertFalse( $other->matches( $current ) );
	}

	public function test_an_input_captured_in_one_process_calculates_in_another_with_the_same_host_facts(): void {
		// Same host facts read by two processes (for example PHP-FPM 8.3 at checkout and CLI 8.4 in cron).
		$checkout = ( new NativePromiseRuntimeCapture( static fn(): array => self::facts( timezone_version_get() ) ) )->capture();
		$cron = ( new NativePromiseRuntimeCapture( static fn(): array => self::facts( timezone_version_get() ) ) )->capture();
		$facts = F::input()->private_facts(); $facts['runtime'] = $checkout;
		$input = \CetechDeliveryEngine\Domain\ServicePromise\PromiseInput::from_array( $facts );
		self::assertSame( 'absolute_window', ( new DeterministicPromiseCalculator( $cron ) )->calculate( $input, [] )->state() );
		$changed = ( new NativePromiseRuntimeCapture( static fn(): array => self::facts( timezone_version_get() . '.next' ) ) )->capture();
		self::assertSame( [ 'source_changed' ], ( new DeterministicPromiseCalculator( $changed ) )->calculate( $input, [] )->private_facts()['reason_codes'] );
	}

	public function test_malformed_facts_refuse(): void {
		foreach ( [ self::facts( '' ), self::facts( '2025.2', 'latest' ), self::facts( '0.system', '2025b', hash( 'sha256', 'both' ) ), self::facts( '0.system', null, 'not-a-digest' ), [ 'timezone_version' => '2025.2' ] ] as $bad ) {
			try { PromiseRuntimeIdentity::derive( $bad ); self::fail( 'Malformed runtime facts escaped.' ); } catch ( \InvalidArgumentException ) { self::addToAssertionCount( 1 ); }
		}
	}
}
