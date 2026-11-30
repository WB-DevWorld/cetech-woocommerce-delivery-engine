<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\RateLimit;

/**
 * Fixed-window budget for the unauthenticated routes (DE-API-012, DE-SEC-007), per client and per
 * fixed route bucket. Over budget, the route answers 429 with `Retry-After` until the minute ends.
 *
 * - The bucket is a constant the route passes in, never the requested route string: WordPress
 *   matches routes case-insensitively, so a requested string would give every case variant its
 *   own budget.
 * - The client is REMOTE_ADDR only. Forwarded headers are not trusted, because any client can set
 *   them; a site behind a proxy must have the proxy set REMOTE_ADDR to the client. An IPv6 client
 *   is counted by its /64, so it cannot rotate addresses inside its own prefix.
 * - The counter key is an HMAC keyed from the site's `nonce` salt, so a stored key does not reveal
 *   the address, even though the IPv4 space is small.
 */
final class PublicRateLimiter {

	/** The public budget: requests per client and route bucket per minute. Adjust it here. */
	public const REQUESTS_PER_MINUTE = 30;

	public const WINDOW_SECONDS = 60;

	/** Transient prefix (to be registered in DataLifecycleManifest by the lead). */
	public const KEY_PREFIX = 'cetech_de_api_rl_';

	private const CONTEXT = 'cetech-de/v1/rate-limit';

	/** @var \Closure(): int */
	private \Closure $clock;

	/** @var \Closure(): string */
	private \Closure $key_source;

	private ?string $key = null;

	/**
	 * @param (callable(): int)|null    $clock      Test seam; production uses time().
	 * @param (callable(): string)|null $key_source Site secret; production uses wp_salt( 'nonce' ).
	 */
	public function __construct(
		private readonly RateLimitStore $store,
		?callable $clock = null,
		private readonly int $budget = self::REQUESTS_PER_MINUTE,
		?callable $key_source = null
	) {
		$this->clock      = null === $clock ? ( static fn (): int => time() ) : \Closure::fromCallable( $clock );
		$this->key_source = null === $key_source
			? ( static fn (): string => ( function_exists( 'wp_salt' ) ? (string) wp_salt( 'nonce' ) : '' ) )
			: \Closure::fromCallable( $key_source );
		if ( $budget < 1 ) {
			throw new \InvalidArgumentException( 'A rate limit budget must be positive.' );
		}
	}

	/**
	 * @param string $client A client address (see client_address()).
	 * @param string $bucket A fixed route bucket, never the requested route string.
	 *
	 * @throws \RuntimeException When the site key is unavailable.
	 */
	public function hit( string $client, string $bucket ): RateLimitDecision {
		$now    = ( $this->clock )();
		$window = intdiv( $now, self::WINDOW_SECONDS );
		$retry  = self::WINDOW_SECONDS - ( $now % self::WINDOW_SECONDS );
		$key    = self::KEY_PREFIX . substr( hash_hmac( 'sha256', self::client_bucket( $client ) . '|' . $bucket . '|' . $window, $this->key() ), 0, 32 );
		$count  = $this->store->increment( $key, $retry );

		if ( null === $count ) {
			// No counter store: the read stays available; the route is cheap and read-only.
			return new RateLimitDecision( true, $this->budget, $retry );
		}

		return new RateLimitDecision( $count <= $this->budget, max( 0, $this->budget - $count ), $retry );
	}

	public static function client_address(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? trim( $_SERVER['REMOTE_ADDR'] ) : '';

		return false !== filter_var( $address, FILTER_VALIDATE_IP ) ? $address : 'unknown';
	}

	/**
	 * The unit a budget is counted for: an IPv4 address as it is, an IPv6 address by its /64 (an
	 * IPv4-mapped IPv6 address as its IPv4 address), anything else as `unknown`.
	 */
	public static function client_bucket( string $address ): string {
		if ( false !== filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return $address;
		}
		if ( false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return 'unknown';
		}
		$packed = inet_pton( $address );
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return 'unknown';
		}
		if ( str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}

		return bin2hex( substr( $packed, 0, 8 ) ) . '::/64';
	}

	private function key(): string {
		if ( null === $this->key ) {
			$secret = ( $this->key_source )();
			if ( strlen( $secret ) < 16 ) {
				throw new \RuntimeException( 'The site key is unavailable.' );
			}
			$this->key = hash_hmac( 'sha256', self::CONTEXT, $secret );
		}

		return $this->key;
	}
}
