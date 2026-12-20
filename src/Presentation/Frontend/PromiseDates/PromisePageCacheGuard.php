<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend\PromiseDates;

/**
 * Keeps promised dates out of the page cache.
 *
 * A date is only right until the next midnight or cut-off, but a page cache (WP Rocket on
 * staging) can serve the same product HTML for hours. When a promised window is printed into a
 * normal page response, that response is marked not cacheable with `DONOTCACHEPAGE`, which WP
 * Rocket and the common page caches honour when they decide to store the buffer. AJAX and REST
 * responses (the variation and matching-location option payloads, the Store API) are never page
 * cached, so they are left alone; nor is any response that shows no date.
 */
final class PromisePageCacheGuard {

	public static function mark(): void {
		if ( self::is_uncached_request() ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	}

	public static function is_uncached_request(): bool {
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return true;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}

		return function_exists( 'wp_is_json_request' ) && wp_is_json_request();
	}
}
