<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ServicePromise\Calculation;

use CetechDeliveryEngine\Domain\ServicePromise\PromiseShape;

/**
 * The runtime identity a promise records: which time-zone data and which calendar arithmetic
 * produced it (format 2).
 *
 * Format 1 hashed the PHP binary, every mapped library and every zoneinfo file on each call. That
 * tied a promise to one interpreter build, so a promise captured by PHP-FPM could never be used by
 * the CLI or cron process on the same host, and it refused every host without `/proc`.
 *
 * Format 2 names only facts that decide the arithmetic and are shared by every PHP process on a
 * host: the time-zone database release and the calculation format. The PHP version, SAPI and
 * binary are deliberately not part of it.
 *
 * Strength:
 * - `release`: the database names its release (bundled timelib data such as `2025.2`, or the
 *   host's `tzdata.zi` release when PHP reads the system database, `0.system`).
 * - `transitions`: PHP reads the system database but its release file is unreadable (for example
 *   under `open_basedir`). The identity then digests the transitions PHP itself reports for a
 *   fixed probe set of zones. It is weaker, and says so in its id, but it never refuses.
 */
final class PromiseRuntimeIdentity {

	public const FORMAT = 2;

	/** Bump when DeterministicPromiseCalculator or PromiseCalendarArithmetic change a result. */
	public const CALCULATION_FORMAT = 1;

	/** Read only in the `transitions` strength; chosen for spread of rules, not for any market. */
	public const PROBE_ZONES = [ 'UTC', 'Europe/London', 'Europe/Paris', 'America/New_York', 'America/Sao_Paulo', 'Africa/Johannesburg', 'Asia/Kolkata', 'Asia/Tokyo', 'Australia/Sydney', 'Pacific/Auckland' ];

	/** The probe window, 2000-01-01 to 2040-01-01 UTC. */
	public const PROBE_FROM = 946684800;
	public const PROBE_UNTIL = 2208988800;

	private const DIGEST_DOMAIN = 'cetech-native-promise-runtime-v2:';

	/**
	 * @param array{timezone_version: string, system_release: ?string, transitions: ?string} $facts
	 * @return array{timezone_data_version: string, runtime_id: string, digest: string}
	 */
	public static function derive( array $facts ): array {
		PromiseShape::fields( $facts, [ 'timezone_version', 'system_release', 'transitions' ] );
		$version = PromiseShape::text( $facts['timezone_version'], 128 );
		$release = $facts['system_release'];
		$transitions = $facts['transitions'];
		if ( null !== $release && ( ! is_string( $release ) || 1 !== preg_match( '/\A[0-9]{4}[a-z]{1,2}\z/D', $release ) ) ) { PromiseShape::invalid(); }
		if ( null !== $transitions ) { PromiseShape::digest( $transitions ); }
		if ( null !== $release && null !== $transitions ) { PromiseShape::invalid(); }

		$strength = null === $transitions ? 'release' : 'transitions';
		$id = 'tz-' . self::slug( $version );
		if ( null !== $release ) { $id .= '-' . $release; }
		if ( null !== $transitions ) { $id .= '-tr' . substr( $transitions, 0, 12 ); }
		$id .= '-c' . self::CALCULATION_FORMAT;

		$canonical = json_encode( [ 'format' => self::FORMAT, 'calculation_format' => self::CALCULATION_FORMAT, 'strength' => $strength, 'timezone_version' => $version, 'system_release' => $release, 'transitions' => $transitions ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );

		return [ 'timezone_data_version' => $version, 'runtime_id' => PromiseShape::id( $id ), 'digest' => hash( 'sha256', self::DIGEST_DOMAIN . $canonical ) ];
	}

	/** True when the identity is the weaker transition fingerprint. */
	public static function is_transition_fingerprint( array $identity ): bool {
		return is_string( $identity['runtime_id'] ?? null ) && 1 === preg_match( '/-tr[a-f0-9]{12}-c[0-9]+\z/D', $identity['runtime_id'] );
	}

	/**
	 * Digest of the transitions PHP reports for the probe zones; independent of the filesystem.
	 *
	 * @param list<string>|null $zones Only for tests.
	 */
	public static function transition_digest( ?array $zones = null ): string {
		$known = array_flip( \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ) );
		$out = [ 'identifiers' => count( $known ) ];
		foreach ( $zones ?? self::PROBE_ZONES as $zone ) {
			if ( ! isset( $known[ $zone ] ) ) { $out['zones'][ $zone ] = null; continue; }
			$rows = ( new \DateTimeZone( $zone ) )->getTransitions( self::PROBE_FROM, self::PROBE_UNTIL );
			$out['zones'][ $zone ] = false === $rows ? null : array_map( static fn( array $row ): array => [ $row['ts'], $row['offset'], $row['isdst'], $row['abbr'] ], $rows );
		}

		return hash( 'sha256', 'cetech-promise-tz-transitions-v1:' . json_encode( $out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) );
	}

	private static function slug( string $value ): string {
		$slug = preg_replace( '/[^A-Za-z0-9_.]+/', '_', $value ) ?? '';
		$slug = trim( $slug, '_.' );
		return '' === $slug ? 'unknown' : substr( $slug, 0, 24 );
	}
}
