<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\RateLimit;

/**
 * Fixed-window budget for the unauthenticated routes (DE-API-012, DE-SEC-007), per client address
 * and route. Over budget, the route answers 429 with `Retry-After` until the minute ends.
 *
 * The client address is REMOTE_ADDR only. Forwarded headers are not trusted, because any client
 * can set them; a site behind a proxy must have the proxy set REMOTE_ADDR to the client.
 */
final class PublicRateLimiter {

	/** The public budget: requests per client address and route per minute. Adjust it here. */
	public const REQUESTS_PER_MINUTE = 30;

	public const WINDOW_SECONDS = 60;

	/** Transient prefix (to be registered in DataLifecycleManifest by the lead). */
	public const KEY_PREFIX = 'cetech_de_api_rl_';

	/** @var \Closure(): int */
	private \Closure $clock;

	/**
	 * @param (callable(): int)|null $clock Test seam; production uses time().
	 */
	public function __construct(
		private readonly RateLimitStore $store,
		?callable $clock = null,
		private readonly int $budget = self::REQUESTS_PER_MINUTE
	) {
		$this->clock = null === $clock ? static fn (): int => time() : \Closure::fromCallable( $clock );
		if ( $budget < 1 ) {
			throw new \InvalidArgumentException( 'A rate limit budget must be positive.' );
		}
	}

	public function hit( string $client, string $route ): RateLimitDecision {
		$now    = ( $this->clock )();
		$window = intdiv( $now, self::WINDOW_SECONDS );
		$retry  = self::WINDOW_SECONDS - ( $now % self::WINDOW_SECONDS );
		$key    = self::KEY_PREFIX . substr( hash( 'sha256', $client . '|' . $route . '|' . $window ), 0, 32 );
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
}
