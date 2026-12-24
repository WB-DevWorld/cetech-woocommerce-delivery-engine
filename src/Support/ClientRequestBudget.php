<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Support;

/**
 * Requests per client address and clock minute for the storefront AJAX endpoints.
 *
 * - The count starts again with every clock minute. Renewing the expiry on each request would make
 *   steady traffic from one address stay blocked for good.
 * - Many shoppers can share one address (mobile networks, a proxy in front of the shop), so a
 *   budget must fit a crowd, not one person.
 * - One transient per client, reused every minute: `<prefix><md5(client)>`.
 */
final class ClientRequestBudget {

	private const WINDOW_SECONDS = 60;

	private \Closure $clock;

	/** @param (callable(): int)|null $clock Only for tests; defaults to time(). */
	public function __construct( private readonly string $prefix, private readonly int $per_minute, ?callable $clock = null ) {
		$this->clock = \Closure::fromCallable( $clock ?? static fn (): int => time() );
	}

	/** Counts the request and says whether it fits. A refused request is not counted. */
	public function allow( string $client, int $cost = 1 ): bool {
		$key    = $this->prefix . md5( $client );
		$window = intdiv( ( $this->clock )(), self::WINDOW_SECONDS );
		$stored = get_transient( $key );
		$hits   = is_array( $stored ) && $window === ( $stored['window'] ?? null ) ? (int) ( $stored['hits'] ?? 0 ) : 0;

		if ( $hits + $cost > $this->per_minute ) {
			return false;
		}
		set_transient( $key, [ 'window' => $window, 'hits' => $hits + $cost ], self::WINDOW_SECONDS );

		return true;
	}
}
