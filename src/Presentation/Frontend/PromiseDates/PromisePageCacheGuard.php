<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend\PromiseDates;

/**
 * Keeps promised dates out of the page cache while product pages stay page-cacheable.
 *
 * A date is only right until the next midnight or cut-off, but a page cache (WP Rocket on
 * staging) can serve the same product HTML for hours. So a product-page date is never placed in a
 * response a page cache may store: PromiseSurfaceTexts asks may_be_page_cached() and, when it is
 * true, leaves the Delivery card on its M2 text. The date reaches the product page only through the
 * selector's AJAX option payloads (variation and matching-location endpoints); AJAX, REST and JSON
 * responses are never page-cached. Nothing here defines `DONOTCACHEPAGE`, so product pages remain
 * cacheable whether or not `enable_promised_dates` is on (Gate A follow-up 2.12).
 */
final class PromisePageCacheGuard {

	/**
	 * True for a normal page response (product page HTML, an embed on any page), which a page cache
	 * may store; false for AJAX, REST and JSON responses.
	 */
	public static function may_be_page_cached(): bool {
		return ! self::is_uncached_request();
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
