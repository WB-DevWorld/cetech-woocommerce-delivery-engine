<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\RateLimit;

/**
 * Counts in the persistent object cache when the site has one (atomic `wp_cache_incr`), else in a
 * transient. Keys hold a hash, never a raw client address (DE-SEC-005).
 */
final class WordPressRateLimitStore implements RateLimitStore {

	public const CACHE_GROUP = 'cetech_de_api_rate';

	public function increment( string $key, int $ttl_seconds ): ?int {
		$ttl_seconds = max( 1, $ttl_seconds );
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_add' ) && function_exists( 'wp_cache_incr' ) ) {
			wp_cache_add( $key, 0, self::CACHE_GROUP, $ttl_seconds );
			$value = wp_cache_incr( $key, 1, self::CACHE_GROUP );

			return false === $value ? null : (int) $value;
		}
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return null;
		}
		$count = max( 0, (int) get_transient( $key ) ) + 1;
		set_transient( $key, $count, $ttl_seconds );

		return $count;
	}
}
