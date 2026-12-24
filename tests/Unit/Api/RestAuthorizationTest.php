<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\RateLimitStore;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Permission callbacks of every route (DE-API-008): anonymous, customer, shop manager,
 * administrator, a shipments-only role and a restricted WCFM vendor.
 */
final class RestAuthorizationTest extends RestTestCase {

	/**
	 * Capabilities as WooCommerce and the plugin grant them by default.
	 *
	 * @return iterable<string, array{0: int, 1: list<string>, 2: bool, 3: true|string}>
	 */
	public static function staff_cases(): iterable {
		yield 'anonymous' => [ 0, [], false, RestErrors::UNAUTHENTICATED ];
		yield 'customer' => [ 7, [ 'read' ], false, RestErrors::FORBIDDEN ];
		yield 'customer holding read_shop_order meta access' => [ 7, [ 'read', 'read_shop_order' ], false, RestErrors::FORBIDDEN ];
		yield 'shop manager' => [ 3, [ 'read', 'read_private_shop_orders', 'edit_shop_orders', 'manage_shipments' ], false, true ];
		yield 'administrator' => [ 1, [ 'read', 'manage_options', 'read_private_shop_orders', 'edit_shop_orders', 'manage_shipments' ], false, true ];
		yield 'woocommerce read key user' => [ 9, [ 'read', 'read_private_shop_orders' ], false, true ];
		yield 'shipments-only staff role' => [ 4, [ 'read', 'manage_shipments' ], false, true ];
		yield 'restricted wcfm vendor with stale caps' => [ 5, [ 'read', 'edit_shop_orders', 'manage_shipments' ], true, RestErrors::FORBIDDEN ];
	}

	/**
	 * @param list<string> $caps
	 */
	#[DataProvider( 'staff_cases' )]
	public function test_staff_read_permission( int $user, array $caps, bool $restricted, true|string $expected ): void {
		$auth   = $this->authorization( $user, $caps, $restricted );
		$result = $auth->staff_read( self::request( '/cetech-de/v1/shipments' ) );

		if ( true === $expected ) {
			self::assertTrue( $result );
			return;
		}
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( $expected, $result->get_error_code() );
		self::assertSame( RestErrors::UNAUTHENTICATED === $expected ? 401 : 403, $result->get_error_data()['status'] ?? null );
	}

	/**
	 * @param list<string> $caps
	 */
	#[DataProvider( 'staff_cases' )]
	public function test_public_read_needs_no_account( int $user, array $caps, bool $restricted ): void {
		self::assertTrue( $this->authorization( $user, $caps, $restricted )->public_read( 'cetech-de/v1/delivery-options' ) );
	}

	/**
	 * @return iterable<string, array{0: int, 1: list<string>, 2: bool, 3: true|int, 4: true|int}>
	 */
	public static function write_cases(): iterable {
		yield 'anonymous' => [ 0, [ 'update_shipment_status', 'manage_shipments' ], false, 401, 401 ];
		yield 'customer' => [ 7, [ 'read' ], false, 403, 403 ];
		yield 'order staff without shipment capabilities' => [ 9, [ 'read_private_shop_orders', 'edit_shop_orders', 'manage_woocommerce' ], false, 403, 403 ];
		yield 'status only' => [ 4, [ 'update_shipment_status' ], false, true, 403 ];
		yield 'shipments only' => [ 4, [ 'manage_shipments' ], false, 403, true ];
		yield 'both' => [ 3, [ 'update_shipment_status', 'manage_shipments' ], false, true, true ];
		yield 'restricted wcfm vendor with stale caps' => [ 5, [ 'update_shipment_status', 'manage_shipments' ], true, 403, 403 ];
	}

	/**
	 * @param list<string> $caps
	 */
	#[DataProvider( 'write_cases' )]
	public function test_write_permissions( int $user, array $caps, bool $restricted, true|int $status, true|int $create ): void {
		$auth    = $this->authorization( $user, $caps, $restricted );
		$outcome = static fn ( bool|\WP_Error $result ): bool|int => $result instanceof \WP_Error ? (int) $result->get_error_data()['status'] : $result;

		self::assertSame( $status, $outcome( $auth->shipment_status_write() ) );
		self::assertSame( $create, $outcome( $auth->shipment_create() ) );
		self::assertSame( $user, $auth->actor() );
	}

	public function test_public_read_is_refused_with_429_and_retry_after_once_over_budget(): void {
		$store = new class() implements RateLimitStore {
			/** @var array<string, int> */
			public array $counts = [];
			public function increment( string $key, int $ttl_seconds ): ?int {
				return $this->counts[ $key ] = ( $this->counts[ $key ] ?? 0 ) + 1;
			}
		};
		$auth = new RestAuthorization( new PublicRateLimiter( $store, static fn (): int => 1_800_000_015, 2, self::site_key() ), static fn (): bool => false, static fn (): int => 0, static fn (): bool => false, static fn (): string => '203.0.113.9' );

		self::assertTrue( $auth->public_read( 'cetech-de/v1/delivery-options' ) );
		self::assertTrue( $auth->public_read( 'cetech-de/v1/delivery-options' ) );
		$refused = $auth->public_read( 'cetech-de/v1/delivery-options' );

		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( RestErrors::RATE_LIMITED, $refused->get_error_code() );
		self::assertSame( [ 'status' => 429, 'retry_after' => 45 ], $refused->get_error_data() );
	}

	public function test_public_permission_counts_a_fixed_bucket_whatever_the_requested_route(): void {
		$store = new class() implements RateLimitStore {
			/** @var array<string, int> */
			public array $counts = [];
			public function increment( string $key, int $ttl_seconds ): ?int {
				return $this->counts[ $key ] = ( $this->counts[ $key ] ?? 0 ) + 1;
			}
		};
		$auth       = new RestAuthorization( new PublicRateLimiter( $store, static fn (): int => 1_800_000_000, 2, self::site_key() ), null, null, null, static fn (): string => '203.0.113.9' );
		$permission = $auth->public_permission( 'cetech-de/v1/delivery-options' );

		self::assertTrue( $permission( self::request( '/cetech-de/v1/delivery-options' ) ) );
		self::assertTrue( $permission( self::request( '/cetech-de/v1/Delivery-Options' ) ) );
		self::assertInstanceOf( \WP_Error::class, $permission( self::request( '/CETECH-DE/v1/delivery-options' ) ) );
		self::assertCount( 1, $store->counts, 'One counter, not one per spelling of the route.' );
	}

	public function test_public_read_fails_closed_without_a_site_key(): void {
		$store = new class() implements RateLimitStore {
			public function increment( string $key, int $ttl_seconds ): ?int {
				return 1;
			}
		};
		$auth   = new RestAuthorization( new PublicRateLimiter( $store, null, 5, static fn (): string => '' ), null, null, null, static fn (): string => '203.0.113.9' );
		$result = $auth->public_read( 'cetech-de/v1/delivery-options' );

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( RestErrors::UNAVAILABLE, $result->get_error_code() );
	}

	/**
	 * @param list<string> $caps
	 */
	private function authorization( int $user, array $caps, bool $restricted ): RestAuthorization {
		$store = new class() implements RateLimitStore {
			public function increment( string $key, int $ttl_seconds ): ?int {
				return 1;
			}
		};

		return new RestAuthorization(
			new PublicRateLimiter( $store, null, PublicRateLimiter::REQUESTS_PER_MINUTE, self::site_key() ),
			static fn ( string $capability ): bool => in_array( $capability, $caps, true ),
			static fn (): int => $user,
			static fn (): bool => $restricted,
			static fn (): string => '198.51.100.4'
		);
	}
}
