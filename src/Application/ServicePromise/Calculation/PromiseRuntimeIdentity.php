<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ServicePromise\Calculation;

use CetechDeliveryEngine\Domain\ServicePromise\PromiseShape;

/**
 * The runtime identity a promise records: which time-zone data and which calendar arithmetic
 * produced it (format 3).
 *
 * - Format 1 hashed the PHP binary, every mapped library and every zoneinfo file on each call. It
 *   refused hosts without `/proc`, and a promise captured by PHP-FPM never matched the CLI.
 * - Format 2 named the host tzdata release when `tzdata.zi` was readable, else a transition
 *   fingerprint. A web pool with `open_basedir` and an unrestricted CLI therefore derived different
 *   identities (verifier review of #208, finding 1).
 * - Format 3 reads no file. It is derived only from what PHP itself reports, so every PHP process
 *   on a host with the same tzdata derives the same identity, whatever its file access:
 *   - `timezone_version_get()`;
 *   - the site time zone's name and its transitions over a fixed window (always included);
 *   - with system tzdata (`0.system`, whose version string names no release), also the transitions
 *     of a fixed probe set of zones;
 *   - the calculation format.
 *
 * The PHP version, SAPI and binary are deliberately not part of it (lane brief). Timelib
 * differences between PHP minor versions on one host (staging: FPM 8.3, CLI 8.4) are an accepted
 * residual risk: CALCULATION_FORMAT covers only the plugin's own arithmetic.
 *
 * Earlier formats still decode everywhere a runtime is stored (the triple shape is unchanged); they
 * simply never match a format 3 identity, so an old input is refused as `source_changed`.
 */
final class PromiseRuntimeIdentity {

	public const FORMAT = 3;

	/** Bump when DeterministicPromiseCalculator or PromiseCalendarArithmetic change a result. */
	public const CALCULATION_FORMAT = 1;

	/** Added with system tzdata; chosen for spread of rules, not for any market. */
	public const PROBE_ZONES = [ 'UTC', 'Europe/London', 'Europe/Paris', 'America/New_York', 'America/Sao_Paulo', 'Africa/Johannesburg', 'Asia/Kolkata', 'Asia/Tokyo', 'Australia/Sydney', 'Pacific/Auckland' ];

	/** The transition window, 2000-01-01 to 2040-01-01 UTC. */
	public const PROBE_FROM = 946684800;
	public const PROBE_UNTIL = 2208988800;

	private const DIGEST_DOMAIN = 'cetech-native-promise-runtime-v3:';

	/**
	 * @param array{timezone_version: string, site_zone: string, transitions: string} $facts
	 * @return array{timezone_data_version: string, runtime_id: string, digest: string}
	 */
	public static function derive( array $facts ): array {
		PromiseShape::fields( $facts, [ 'timezone_version', 'site_zone', 'transitions' ] );
		$version = PromiseShape::text( $facts['timezone_version'], 128 );
		$zone = PromiseShape::text( $facts['site_zone'], 128 );
		$transitions = PromiseShape::digest( $facts['transitions'] );
		$id = 'tz-' . self::slug( $version ) . '-z' . substr( $transitions, 0, 12 ) . '-c' . self::CALCULATION_FORMAT;
		$canonical = json_encode( [ 'format' => self::FORMAT, 'calculation_format' => self::CALCULATION_FORMAT, 'timezone_version' => $version, 'site_zone' => $zone, 'transitions' => $transitions ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );

		return [ 'timezone_data_version' => $version, 'runtime_id' => PromiseShape::id( $id ), 'digest' => hash( 'sha256', self::DIGEST_DOMAIN . $canonical ) ];
	}

	/** The zones whose transitions an identity covers: the site zone first, then the probe set with system tzdata. */
	public static function zones( string $timezone_version, string $site_zone ): array {
		$zones = [ $site_zone ];
		if ( '0.system' === $timezone_version ) { foreach ( self::PROBE_ZONES as $zone ) { if ( $zone !== $site_zone ) { $zones[] = $zone; } } }

		return $zones;
	}

	/**
	 * Digest of the transitions PHP reports for these zones; reads no file. A name PHP does not
	 * know, or an offset zone such as `+00:00`, contributes its name and no transitions.
	 *
	 * @param list<string> $zones
	 */
	public static function transition_digest( array $zones ): string {
		$out = [];
		foreach ( $zones as $zone ) {
			try { $rows = ( new \DateTimeZone( $zone ) )->getTransitions( self::PROBE_FROM, self::PROBE_UNTIL ); } catch ( \Throwable ) { $rows = false; }
			$out[] = [ $zone, false === $rows ? null : array_map( static fn( array $row ): array => [ $row['ts'], $row['offset'], $row['isdst'], $row['abbr'] ], $rows ) ];
		}

		return hash( 'sha256', 'cetech-promise-tz-transitions-v2:' . json_encode( $out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) );
	}

	private static function slug( string $value ): string {
		$slug = preg_replace( '/[^A-Za-z0-9_.]+/', '_', $value ) ?? '';
		$slug = trim( $slug, '_.' );
		return '' === $slug ? 'unknown' : substr( $slug, 0, 24 );
	}
}
