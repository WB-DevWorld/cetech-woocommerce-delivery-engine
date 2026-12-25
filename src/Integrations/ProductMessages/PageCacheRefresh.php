<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\ProductMessages;

use CetechDeliveryEngine\Application\ProductMessage\ProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;

/**
 * Empties the shop's page cache when messages change, and at the minute one starts or ends.
 *
 * A stored page would otherwise go on showing the old messages until the cache runs out. An ended
 * message is also hidden in the browser, so a cache this class does not know can only be late with a
 * message that starts.
 */
final class PageCacheRefresh {

	/** Runs in WP-Cron, once for each start or end. */
	public const HOOK = 'cetech_de_product_messages_turn';

	/** @param \Closure(): ProductMessages $messages */
	public function __construct( private \Closure $messages ) {
	}

	public function register(): void {
		add_action( ProductMessageStore::CHANGED_ACTION, [ $this, 'refresh' ] );
		add_action( self::HOOK, [ $this, 'refresh' ] );
		add_action( 'admin_init', [ $this, 'plan' ] );
	}

	public function refresh(): void {
		self::empty_page_caches();
		wp_clear_scheduled_hook( self::HOOK );
		$this->plan();
	}

	/** Also from the admin, for messages that were written before the feature was switched on again. */
	public function plan(): void {
		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		$next = ( $this->messages )()->next_change();
		if ( null !== $next ) {
			wp_schedule_single_event( $next, self::HOOK );
		}
	}

	public static function empty_page_caches(): void {
		// WP Rocket, WP Super Cache and W3 Total Cache. LiteSpeed Cache listens to an action.
		foreach ( [ 'rocket_clean_domain', 'wp_cache_clear_cache', 'w3tc_flush_posts' ] as $empty ) {
			if ( function_exists( $empty ) ) {
				$empty();
			}
		}
		do_action( 'litespeed_purge_all' );
	}
}
