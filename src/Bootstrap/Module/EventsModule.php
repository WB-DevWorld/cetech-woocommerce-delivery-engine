<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Application\Events\AuditEventMapper;
use CetechDeliveryEngine\Application\Events\EventCollector;
use CetechDeliveryEngine\Application\Events\EventWorker;
use CetechDeliveryEngine\Application\Events\OrderFreezeCapture;
use CetechDeliveryEngine\Application\Events\ShipmentEventMapper;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Webhooks\WebhookSecretBox;
use CetechDeliveryEngine\Application\Webhooks\WebhookSender;
use CetechDeliveryEngine\Application\Webhooks\WebhookStore;
use CetechDeliveryEngine\Application\Webhooks\WebhookSubscriptionService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Events\EventWorkerSchedule;
use CetechDeliveryEngine\Infrastructure\Events\OptionEventCursorStore;
use CetechDeliveryEngine\Infrastructure\Events\WpdbEventOutbox;
use CetechDeliveryEngine\Infrastructure\Events\WpdbEventSource;
use CetechDeliveryEngine\Infrastructure\Persistence\ShipmentSchema;
use CetechDeliveryEngine\Infrastructure\Webhooks\WpdbWebhookStore;
use CetechDeliveryEngine\Infrastructure\Webhooks\WpHttpWebhookTransport;
use CetechDeliveryEngine\Infrastructure\WordPress\ActionSchedulerReadiness;
use CetechDeliveryEngine\Presentation\Webhooks\WebhookCliCommand;
use CetechDeliveryEngine\Support\Logger;

/**
 * Owned by lane L8 (domain events and webhooks); see docs/m3-m8/LANE-PLAN.md and docs/api/EVENTS.md.
 *
 * With `enable_webhooks` off (the default) nothing is recorded or sent. The one hook that stays is
 * the background callback, which removes its own schedule if the switch was turned off.
 */
final class EventsModule implements PluginModule {

	public const SWITCH = 'enable_webhooks';

	public function id(): string {
		return 'events';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( WebhookStore::class, static fn (): WebhookStore => new WpdbWebhookStore() );
		$container->singleton( WebhookSecretBox::class, static fn (): WebhookSecretBox => new WebhookSecretBox() );
		$container->singleton(
			EventCollector::class,
			static function ( ServiceContainer $c ): EventCollector {
				$shipments = $c->get( ShipmentRepositoryInterface::class );
				$shipment  = new ShipmentEventMapper( $c->has( PublicGroupReference::class ) ? $c->get( PublicGroupReference::class ) : new PublicGroupReference() );
				$audit     = new AuditEventMapper();

				return new EventCollector(
					[
						new WpdbEventSource( ShipmentEventMapper::SOURCE, ShipmentSchema::EVENTS_SUFFIX, static fn ( array $row ) => $shipment->map( $row, $shipments->findById( (int) $row['shipment_id'] ) ) ),
						new WpdbEventSource( AuditEventMapper::SOURCE, 'audit_log', $audit->map( ... ) ),
					],
					new WpdbEventOutbox(),
					new OptionEventCursorStore()
				);
			}
		);
		$container->singleton(
			EventWorker::class,
			static fn ( ServiceContainer $c ): EventWorker => new EventWorker(
				$c->get( EventCollector::class ),
				$c->get( WebhookStore::class ),
				new WebhookSender( $c->get( WebhookStore::class ), new WpHttpWebhookTransport(), $c->get( WebhookSecretBox::class ), $c->get( Logger::class ), self::site_hash( ... ) ),
				$c->get( Logger::class )
			)
		);
		$container->singleton(
			WebhookSubscriptionService::class,
			static fn ( ServiceContainer $c ): WebhookSubscriptionService => new WebhookSubscriptionService( $c->get( WebhookStore::class ), $c->get( WebhookSecretBox::class ), self::url_allowed( ... ), self::site_hash( ... ) )
		);
		$container->singleton(
			OrderFreezeCapture::class,
			static fn ( ServiceContainer $c ): OrderFreezeCapture => new OrderFreezeCapture( new WpdbEventOutbox(), $c->get( OrderDeliverySnapshotReader::class ), $c->get( Logger::class ) )
		);
	}

	public function boot( ServiceContainer $container ): void {
		add_action(
			EventWorkerSchedule::HOOK,
			static function () use ( $container ): void {
				if ( self::switched_on( $container ) ) {
					$container->get( EventWorker::class )->run();
				} else {
					// At the end of the request: Action Scheduler plans the next run right after this callback.
					add_action( 'shutdown', [ EventWorkerSchedule::class, 'clear' ], 100, 0 );
				}
			}
		);
		if ( ! self::switched_on( $container ) ) {
			return;
		}

		$container->get( OrderFreezeCapture::class )->register();
		// Checked on staff and background requests only, so shoppers' pages do no extra query.
		if ( is_admin() || wp_doing_cron() ) {
			if ( ActionSchedulerReadiness::is_initialized() ) {
				EventWorkerSchedule::ensure();
			} else {
				add_action( 'action_scheduler_init', [ EventWorkerSchedule::class, 'ensure' ], 20, 0 );
			}
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( WebhookCliCommand::NAME, new WebhookCliCommand( $container->get( WebhookSubscriptionService::class ), $container->get( WebhookStore::class ), $container->get( EventWorker::class ) ) );
		}
	}

	private static function switched_on( ServiceContainer $container ): bool {
		return $container->has( FeatureFlags::class ) && $container->get( FeatureFlags::class )->is_enabled( self::SWITCH );
	}

	private static function site_hash(): string {
		return hash( 'sha256', untrailingslashit( strtolower( (string) home_url() ) ) );
	}

	/** Public https addresses only; plain http is accepted on a site marked as a local environment. */
	private static function url_allowed( string $url ): bool {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

		return ( 'https' === $scheme || ( 'http' === $scheme && 'local' === wp_get_environment_type() ) ) && false !== wp_http_validate_url( $url );
	}
}
