<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

/**
 * Keeps a product page out of the page cache when its HTML is not for everyone: it prints this
 * shopper's delivery location and fee, or a notice that checkout is paused. A page cache that
 * stored it would serve one shopper's location to the next, or keep the pause notice up after
 * checkout is resumed.
 *
 * ProductDeliverySelectorRenderer announces such a page with self::ACTION. Every other product
 * page, including one with promised dates or embeds, stays page-cacheable (Gate A follow-up 2.12).
 * A stored copy is still served to a shopper with a location; only storing this response is
 * prevented.
 */
final class ShopperPageCacheGuard {

	public const ACTION = 'cetech_de_product_page_not_shareable';

	public function register(): void {
		add_action( self::ACTION, [ self::class, 'keep_out_of_cache' ] );
	}

	/** Page caches read the constant when the page ends, so this still works after output has begun. */
	public static function keep_out_of_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		if ( function_exists( 'nocache_headers' ) && ! headers_sent() ) {
			nocache_headers();
		}
	}
}
