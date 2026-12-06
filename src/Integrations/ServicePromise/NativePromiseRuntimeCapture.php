<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\ServicePromise;

use CetechDeliveryEngine\Application\ServicePromise\Calculation\PromiseRuntimeIdentity;

/**
 * Host capture of the promise runtime identity (PromiseRuntimeIdentity format 3).
 *
 * - **Memo.** Computed once and then served from a static memo. Under PHP-FPM static properties
 *   reset per request, so that is once per request; a product page that asks several times pays
 *   for one capture.
 * - **No file access.** It reads no file: only what PHP reports (the tzdata version and zone
 *   transitions) and the WordPress site time zone. PHP-FPM with `open_basedir` and an unrestricted
 *   CLI on one host therefore derive the same identity, so a promise captured at checkout stays
 *   usable by a later cron or CLI process.
 * - **Never refuses**, including on hosts without `/proc`.
 */
final class NativePromiseRuntimeCapture {

	private static ?array $process = null;
	private ?\Closure $reader;
	private ?array $memo = null;

	/**
	 * @param (callable(): array{timezone_version: string, site_zone: string, transitions: string})|null $reader
	 *        Only for tests; the default reads this process once.
	 */
	public function __construct( ?callable $reader = null ) {
		$this->reader = null === $reader ? null : \Closure::fromCallable( $reader );
	}

	/** @return array{timezone_data_version: string, runtime_id: string, digest: string} */
	public function capture(): array {
		if ( null === $this->reader ) {
			return self::$process ??= PromiseRuntimeIdentity::derive( self::native_facts() );
		}

		return $this->memo ??= PromiseRuntimeIdentity::derive( ( $this->reader )() );
	}

	/**
	 * @param string|null $site_zone Only for tests; defaults to the WordPress site time zone (UTC without WordPress).
	 * @return array{timezone_version: string, site_zone: string, transitions: string}
	 */
	public static function native_facts( ?string $site_zone = null ): array {
		$version = timezone_version_get();
		$zone = $site_zone ?? self::site_zone();

		return [ 'timezone_version' => $version, 'site_zone' => $zone, 'transitions' => PromiseRuntimeIdentity::transition_digest( PromiseRuntimeIdentity::zones( $version, $zone ) ) ];
	}

	private static function site_zone(): string {
		if ( function_exists( 'wp_timezone_string' ) ) {
			$zone = wp_timezone_string();
			if ( is_string( $zone ) && '' !== trim( $zone ) && strlen( $zone ) <= 128 ) {
				// The same normalized zone the engine calculates in (+00:00 is UTC); an unusable offset keeps its raw name.
				try { return \CetechDeliveryEngine\Application\PromiseRules\PromiseSiteTimezone::normalize( $zone ); } catch ( \InvalidArgumentException ) { return $zone; }
			}
		}

		return 'UTC';
	}
}
