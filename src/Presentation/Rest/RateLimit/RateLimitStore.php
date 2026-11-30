<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\RateLimit;

/**
 * A short-lived counter for the public rate limit.
 */
interface RateLimitStore {

	/**
	 * Add one to the counter and return the new value, or null when no store is available.
	 */
	public function increment( string $key, int $ttl_seconds ): ?int;
}
