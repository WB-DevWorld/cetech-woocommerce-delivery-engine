<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\Returns\ReturnPolicyHistory;
use CetechDeliveryEngine\Application\Returns\ReturnRefund;
use CetechDeliveryEngine\Application\Returns\ReturnRequests;
use CetechDeliveryEngine\Application\Returns\ReturnService;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\ReturnSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbReturnStore;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\Returns\ReturnRefundPanel;
use CetechDeliveryEngine\Presentation\Admin\Returns\ReturnsPage;
use CetechDeliveryEngine\Presentation\Email\Returns\ReturnRequestedEmail;
use CetechDeliveryEngine\Presentation\Email\Returns\ReturnUpdateEmail;
use CetechDeliveryEngine\Presentation\Frontend\CustomerReturnForm;
use CetechDeliveryEngine\Presentation\Frontend\CustomerReturnsRenderer;

/**
 * Goods that come back.
 *
 * With `enable_returns` off (the default) staff see no screen and customers see nothing about returns.
 * Needs shipment records, because a return is about the goods of one shipment or pickup.
 */
final class ReturnsModule implements PluginModule {

	public const SWITCH = 'enable_returns';

	/** Customers ask for a return themselves. Nothing without the switch above. */
	public const REQUESTS_SWITCH = 'enable_return_requests';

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
			static fn ( ServiceContainer $c ): ReturnsPage => new ReturnsPage( $c->get( ReturnStore::class ), $c->get( ReturnService::class ), $c->get( ReturnPolicyHistory::class ), $c->get( ShipmentRepositoryInterface::class ), $c->get( ShipmentWorkspaceQuery::class ), $c->get( AdminActionHandler::class ), new ReturnRefundPanel( new ReturnRefund( $c->get( ReturnService::class ) ) ), $c->get( FeatureFlags::class )->is_enabled( self::REQUESTS_SWITCH ) )
		);
		$container->singleton(
			CustomerReturnForm::class,
			static fn ( ServiceContainer $c ): CustomerReturnForm => new CustomerReturnForm( new ReturnRequests( $c->get( ReturnService::class ), $c->get( ReturnStore::class ), $c->get( ShipmentRepositoryInterface::class ), $c->get( ReturnPolicyHistory::class ), static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now' ) ), $c->get( ReturnPolicyHistory::class ), new DeliveryStatusLinks( $c->get( FeatureFlags::class ) ) )
		);
		$container->singleton(
			CustomerReturnsRenderer::class,
			static fn ( ServiceContainer $c ): CustomerReturnsRenderer => new CustomerReturnsRenderer( $c->get( ReturnStore::class ), $c->get( ReturnPolicyHistory::class ), form: $c->get( FeatureFlags::class )->is_enabled( self::REQUESTS_SWITCH ) ? $c->get( CustomerReturnForm::class ) : null )
		);
	}

	public function boot( ServiceContainer $container ): void {
		$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : null;
		if ( null === $flags || ! $flags->is_enabled( self::SWITCH ) || ! $flags->is_enabled( 'enable_shipment_records' ) || ! ReturnSchema::is_ready() ) {
			return;
		}
		// Staff change returns in the admin area and customers ask on the shop's pages. WooCommerce sends both.
		add_filter( 'woocommerce_email_actions', static fn ( mixed $actions ): array => [ ...array_values( (array) $actions ), ReturnService::STEP_ACTION ] );
		add_filter(
			'woocommerce_email_classes',
			static fn ( mixed $emails ): array => (array) $emails + [
				'CETECH_DE_ReturnUpdateEmail'    => new ReturnUpdateEmail( $container->get( ReturnStore::class ), $flags, new DeliveryStatusLinks( $flags ) ),
				'CETECH_DE_ReturnRequestedEmail' => new ReturnRequestedEmail( $container->get( ReturnStore::class ) ),
			]
		);
		if ( is_admin() ) {
			$container->get( ReturnsPage::class )->register();
		} else {
			$container->get( CustomerReturnsRenderer::class )->register();
			if ( $flags->is_enabled( self::REQUESTS_SWITCH ) ) {
				$container->get( CustomerReturnForm::class )->register();
			}
		}
	}
}
