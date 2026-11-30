<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter;

/**
 * Permission callbacks for every `cetech-de/v1` route (DE-API-008, DE-SEC-001).
 *
 * Staff routes (orders, shipments) need a signed-in user holding one of:
 * - `read_private_shop_orders`, the capability WooCommerce's own order REST read checks
 *   (`wc_rest_check_post_permissions( 'shop_order', 'read' )`), so a WooCommerce REST key that can
 *   read `/wc/v3/orders` can read these routes too;
 * - `edit_shop_orders`;
 * - the plugin's `manage_shipments`.
 * The meta capability `read_shop_order` is not used: on the legacy post store it can map to the
 * plain `read` capability for an order's author, which would admit customers. Restricted WCFM
 * vendors are refused even when their role still holds a capability (AdminPageAccess).
 *
 * The public route needs no account and is rate-limited per client address and route.
 */
final class RestAuthorization {

	/** @var list<string> */
	public const STAFF_READ_CAPABILITIES = [ 'read_private_shop_orders', 'edit_shop_orders', 'manage_shipments' ];

	/** @var \Closure(string): bool */
	private \Closure $can;

	/** @var \Closure(): int */
	private \Closure $user_id;

	/** @var \Closure(): bool */
	private \Closure $restricted;

	/** @var \Closure(): string */
	private \Closure $client;

	/**
	 * @param (callable(string): bool)|null $can        Production uses current_user_can().
	 * @param (callable(): int)|null        $user_id    Production uses get_current_user_id().
	 * @param (callable(): bool)|null       $restricted Production uses AdminPageAccess (WCFM vendors).
	 * @param (callable(): string)|null     $client     Production uses REMOTE_ADDR.
	 */
	public function __construct(
		private readonly PublicRateLimiter $limiter,
		?callable $can = null,
		?callable $user_id = null,
		?callable $restricted = null,
		?callable $client = null
	) {
		$this->can        = null === $can ? ( static fn ( string $capability ): bool => ( function_exists( 'current_user_can' ) && current_user_can( $capability ) ) ) : \Closure::fromCallable( $can );
		$this->user_id    = null === $user_id ? ( static fn (): int => ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 ) ) : \Closure::fromCallable( $user_id );
		$this->restricted = null === $restricted ? ( static fn (): bool => AdminPageAccess::current_user_is_restricted() ) : \Closure::fromCallable( $restricted );
		$this->client     = null === $client ? ( static fn (): string => PublicRateLimiter::client_address() ) : \Closure::fromCallable( $client );
	}

	public function staff_read( mixed $request = null ): bool|\WP_Error {
		unset( $request );
		if ( ( $this->user_id )() <= 0 ) {
			return RestErrors::unauthenticated();
		}
		if ( ( $this->restricted )() ) {
			return RestErrors::forbidden();
		}
		foreach ( self::STAFF_READ_CAPABILITIES as $capability ) {
			if ( ( $this->can )( $capability ) ) {
				return true;
			}
		}

		return RestErrors::forbidden();
	}

	/**
	 * The permission callback of a public route, counted against a fixed bucket.
	 *
	 * @param string $bucket A constant naming the route. Never the requested route string: WordPress
	 *                       matches routes case-insensitively, so `/Delivery-Options` and
	 *                       `/delivery-options` reach the same handler and must share one budget.
	 */
	public function public_permission( string $bucket ): \Closure {
		return fn ( mixed $request = null ): bool|\WP_Error => $this->public_read( $bucket );
	}

	public function public_read( string $bucket ): bool|\WP_Error {
		try {
			$decision = $this->limiter->hit( ( $this->client )(), $bucket );
		} catch ( \Throwable ) {
			return RestErrors::unavailable();
		}

		return $decision->allowed ? true : RestErrors::rate_limited( $decision->retry_after );
	}
}
