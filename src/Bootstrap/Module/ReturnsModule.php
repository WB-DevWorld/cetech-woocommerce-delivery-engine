<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Returns\ReturnPolicyHistory;
use CetechDeliveryEngine\Application\Returns\ReturnService;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\ReturnSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbReturnStore;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\Returns\ReturnsPage;
use CetechDeliveryEngine\Presentation\Frontend\CustomerReturnsRenderer;

/**
 * Goods that come back.
 *
 * With `enable_returns` off (the default) staff see no screen and customers see nothing about returns.
 * Needs shipment records, because a return is about the goods of one shipment or pickup.
 */
final class ReturnsModule implements PluginModule {

	public const SWITCH = 'enable_returns';

	public function id(): string {
		return 'returns';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( ReturnStore::class, static fn (): ReturnStore => new WpdbReturnStore() );
		$container->singleton( ReturnPolicyHistory::class, static fn (): ReturnPolicyHistory => new ReturnPolicyHistory() );
		$container->singleton(
			ReturnService::class,
			static fn ( ServiceContainer $c ): ReturnService => new ReturnService( $c->get( ReturnStore::class ), $c->get( ShipmentRepositoryInterface::class ), static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now' ) )
		);
		$container->singleton(
			ReturnsPage::class,
			static fn ( ServiceContainer $c ): ReturnsPage => new ReturnsPage( $c->get( ReturnStore::class ), $c->get( ReturnService::class ), $c->get( ReturnPolicyHistory::class ), $c->get( ShipmentRepositoryInterface::class ), $c->get( ShipmentWorkspaceQuery::class ), $c->get( AdminActionHandler::class ) )
		);
		$container->singleton(
			CustomerReturnsRenderer::class,
			static fn ( ServiceContainer $c ): CustomerReturnsRenderer => new CustomerReturnsRenderer( $c->get( ReturnStore::class ), $c->get( ReturnPolicyHistory::class ) )
		);
	}

	public function boot( ServiceContainer $container ): void {
		$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : null;
		if ( null === $flags || ! $flags->is_enabled( self::SWITCH ) || ! $flags->is_enabled( 'enable_shipment_records' ) || ! ReturnSchema::is_ready() ) {
			return;
		}
		if ( is_admin() ) {
			$container->get( ReturnsPage::class )->register();
		} else {
			$container->get( CustomerReturnsRenderer::class )->register();
		}
	}
}
