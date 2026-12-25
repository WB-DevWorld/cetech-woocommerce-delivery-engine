<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Rider\RiderDeliveryService;
use CetechDeliveryEngine\Application\Rider\RiderLinks;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Domain\Rider\RiderStore;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\RiderSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbRiderStore;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\Rider\RidersPage;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\WordPressRateLimitStore;
use CetechDeliveryEngine\Presentation\Rider\RiderPage;
use CetechDeliveryEngine\Support\Logger;

/**
 * Riders and their phone page.
 *
 * With `enable_rider_page` off (the default) there is no staff screen, and every rider link is an
 * ordinary visit to the shop's front page. Needs shipment records, because riders work on shipments.
 */
final class RiderPageModule implements PluginModule {

	public const SWITCH = 'enable_rider_page';

	public function id(): string {
		return 'rider_page';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( RiderStore::class, static fn (): RiderStore => new WpdbRiderStore() );
		$container->singleton( RiderLinks::class, static fn ( ServiceContainer $c ): RiderLinks => new RiderLinks( $c->get( RiderStore::class ) ) );
		$container->singleton(
			RiderDeliveryService::class,
			static fn ( ServiceContainer $c ): RiderDeliveryService => new RiderDeliveryService(
				$c->get( RiderStore::class ),
				$c->get( ShipmentRepositoryInterface::class ),
				$c->get( ShipmentWorkspaceQuery::class ),
				$c->get( ShipmentStatusService::class ),
				$c->get( CodAwaitingShipmentEvaluator::class ),
				static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', wp_timezone() )
			)
		);
		$container->singleton(
			RiderPage::class,
			static fn ( ServiceContainer $c ): RiderPage => new RiderPage( $c->get( RiderLinks::class ), $c->get( RiderDeliveryService::class ), new PublicRateLimiter( new WordPressRateLimitStore() ), $c->get( Logger::class ) )
		);
		$container->singleton(
			RidersPage::class,
			static fn ( ServiceContainer $c ): RidersPage => new RidersPage( $c->get( RiderStore::class ), $c->get( RiderLinks::class ), $c->get( RiderDeliveryService::class ), $c->get( ShipmentRepositoryInterface::class ), $c->get( ShipmentWorkspaceQuery::class ), $c->get( AdminActionHandler::class ), $c->has( FeatureFlags::class ) && DeliveryLabelsModule::is_on( $c->get( FeatureFlags::class ) ) )
		);
	}

	public function boot( ServiceContainer $container ): void {
		$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : null;
		if ( null === $flags || ! $flags->is_enabled( self::SWITCH ) || ! $flags->is_enabled( 'enable_shipment_records' ) || ! self::tables_ready() ) {
			return;
		}
		if ( is_admin() ) {
			$container->get( RidersPage::class )->register();
		} else {
			$container->get( RiderPage::class )->register();
		}
	}

	private static function tables_ready(): bool {
		return version_compare( (string) get_option( SchemaVersion::OPTION_NAME, '0' ), RiderSchema::VERSION, '>=' );
	}
}
