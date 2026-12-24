<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\CleanStart;

use CetechDeliveryEngine\Application\Bulk\Queue\ActionSchedulerQueue;
use CetechDeliveryEngine\Application\CleanStart\CleanStartSite;
use CetechDeliveryEngine\Application\Geography\Schema6CoverageUpgradeService;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Domain\Configuration\CatalogReadinessSignal;
use CetechDeliveryEngine\Infrastructure\Events\EventWorkerSchedule;
use CetechDeliveryEngine\Infrastructure\WordPress\ActionSchedulerReadiness;

final class WordPressCleanStartSite implements CleanStartSite {

	public function is_network(): bool {
		return is_multisite();
	}

	public function database_is_current(): bool {
		return SchemaVersion::TARGET === (string) get_option( SchemaVersion::OPTION_NAME, '' );
	}

	public function bulk_worker_is_running(): bool {
		return ActionSchedulerReadiness::in_progress_count( ActionSchedulerQueue::HOOK, ActionSchedulerQueue::GROUP ) > 0;
	}

	public function event_worker_is_running(): bool {
		return ActionSchedulerReadiness::in_progress_count( EventWorkerSchedule::HOOK, EventWorkerSchedule::GROUP ) > 0;
	}

	public function coverage_update_is_running(): bool {
		$state = get_option( Schema6CoverageUpgradeService::OPTION_KEY, [] );

		return is_array( $state ) && Schema6CoverageUpgradeService::STATUS_RUNNING === ( $state['status'] ?? '' ) && (int) ( $state['lease_expires_at'] ?? 0 ) > time();
	}

	public function identity(): array {
		return [
			'url'         => (string) home_url(),
			'environment' => wp_get_environment_type(),
			'plugin'      => defined( 'CETECH_DE_VERSION' ) ? (string) CETECH_DE_VERSION : '',
			'database'    => (string) get_option( SchemaVersion::OPTION_NAME, '' ),
		];
	}

	public function forget( array $touched ): void {
		foreach ( [ ...( $touched['options'] ?? [] ), 'alloptions', 'notoptions' ] as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		if ( ! isset( $touched['orders'] ) ) {
			return; // Only a receipt was written.
		}
		foreach ( $touched['users'] ?? [] as $user_id ) {
			wp_cache_delete( $user_id, 'user_meta' );
		}
		$orders = $touched['orders'];
		foreach ( [ ...$orders, ...( $touched['items'] ?? [] ) ] as $id ) {
			// WooCommerce keeps the meta of orders and order items under this prefix.
			\WC_Cache_Helper::invalidate_cache_group( 'object_' . $id );
		}
		foreach ( $touched['items'] ?? [] as $id ) {
			wp_cache_delete( 'item-' . $id, 'order-items' );
			wp_cache_delete( $id, 'order_item_meta' );
		}
		foreach ( $orders as $id ) {
			wp_cache_delete( $id, 'post_meta' );
			wp_cache_delete( 'order-items-' . $id, 'orders' );
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
		}
		if ( [] !== $orders ) {
			$store = \WC_Data_Store::load( 'order' );
			if ( $store->has_callable( 'clear_cached_data' ) ) {
				$store->clear_cached_data( $orders );
			}
		}
		\WC_Cache_Helper::invalidate_cache_group( defined( 'WC_SESSION_CACHE_GROUP' ) ? WC_SESSION_CACHE_GROUP : 'wc_session_id' );
		// Changes the version in every cached shipping rate, so no old delivery price is offered again.
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		ActionSchedulerReadiness::unschedule_all( ActionSchedulerQueue::HOOK, ActionSchedulerQueue::GROUP );
		CatalogReadinessSignal::changed( 'clean_start' );
	}
}
