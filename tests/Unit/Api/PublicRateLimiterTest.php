<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\RateLimitStore;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\WordPressRateLimitStore;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;

/**
 * The public budget (DE-API-012, DE-SEC-007): a fixed window per client address and route, one
 * constant to adjust, Retry-After until the window ends, no raw address in any key.
 */
final class PublicRateLimiterTest extends RestTestCase {

	private int $now = 1_800_000_000;

	public function test_budget_is_one_small_constant(): void {
		self::assertSame( 30, PublicRateLimiter::REQUESTS_PER_MINUTE );
		self::assertSame( 60, PublicRateLimiter::WINDOW_SECONDS );
	}

	public function test_allows_the_budget_then_refuses_until_the_window_ends(): void {
		$limiter = $this->limiter( $store = $this->store(), 3 );
		$this->now = 1_800_000_010; // 10 s into a window (1_800_000_000 is a multiple of 60 + 0).

		$decisions = [];
		for ( $i = 0; $i < 4; $i++ ) {
			$decisions[] = $limiter->hit( '203.0.113.9', '/cetech-de/v1/delivery-options' );
		}
		self::assertSame( [ true, true, true, false ], array_map( static fn ( $d ): bool => $d->allowed, $decisions ) );
		self::assertSame( [ 2, 1, 0, 0 ], array_map( static fn ( $d ): int => $d->remaining, $decisions ) );
		self::assertSame( 50, $decisions[3]->retry_after );

		$this->now = 1_800_000_060; // The next window.
		self::assertTrue( $limiter->hit( '203.0.113.9', '/cetech-de/v1/delivery-options' )->allowed );
	}

	public function test_clients_and_routes_have_separate_budgets(): void {
		$limiter = $this->limiter( $this->store(), 1 );

		self::assertTrue( $limiter->hit( '203.0.113.9', '/cetech-de/v1/delivery-options' )->allowed );
		self::assertFalse( $limiter->hit( '203.0.113.9', '/cetech-de/v1/delivery-options' )->allowed );
		self::assertTrue( $limiter->hit( '198.51.100.4', '/cetech-de/v1/delivery-options' )->allowed );
		self::assertTrue( $limiter->hit( '203.0.113.9', '/cetech-de/v1/other' )->allowed );
	}

	public function test_keys_hold_a_hash_never_the_client_address(): void {
		$store = $this->store();
		$this->limiter( $store, 5 )->hit( '203.0.113.9', '/cetech-de/v1/delivery-options' );
		$key = array_key_first( $store->counts );

		self::assertMatchesRegularExpression( '/\Acetech_de_api_rl_[a-f0-9]{32}\z/', (string) $key );
		self::assertStringNotContainsString( '203.0.113', (string) $key );
		self::assertLessThanOrEqual( 172, strlen( (string) $key ), 'Fits a transient name.' );
	}

	public function test_a_missing_store_keeps_the_read_available(): void {
		$store = new class() implements RateLimitStore {
			public function increment( string $key, int $ttl_seconds ): ?int {
				return null;
			}
		};

		self::assertTrue( $this->limiter( $store, 1 )->hit( 'x', 'y' )->allowed );
	}

	public function test_wordpress_store_counts_in_a_transient_without_an_object_cache(): void {
		$store = new WordPressRateLimitStore();

		self::assertSame( 1, $store->increment( 'cetech_de_api_rl_' . str_repeat( 'a', 32 ), 30 ) );
		self::assertSame( 2, $store->increment( 'cetech_de_api_rl_' . str_repeat( 'a', 32 ), 30 ) );
		self::assertSame( 2, $GLOBALS['cetech_de_test_transients'][ 'cetech_de_api_rl_' . str_repeat( 'a', 32 ) ] ?? null );
	}

	public function test_client_address_is_remote_addr_only_and_validated(): void {
		$_SERVER['REMOTE_ADDR']          = '203.0.113.9';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.1';
		self::assertSame( '203.0.113.9', PublicRateLimiter::client_address() );
		$_SERVER['REMOTE_ADDR'] = 'not an address';
		self::assertSame( 'unknown', PublicRateLimiter::client_address() );
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	}

	private function limiter( RateLimitStore $store, int $budget ): PublicRateLimiter {
		return new PublicRateLimiter( $store, fn (): int => $this->now, $budget );
	}

	private function store(): RateLimitStore {
		return new class() implements RateLimitStore {
			/** @var array<string, int> */
			public array $counts = [];
			public function increment( string $key, int $ttl_seconds ): ?int {
				return $this->counts[ $key ] = ( $this->counts[ $key ] ?? 0 ) + 1;
			}
		};
	}
}
