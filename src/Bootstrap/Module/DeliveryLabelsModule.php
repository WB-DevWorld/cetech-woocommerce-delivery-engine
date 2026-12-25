<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Shipment\ContactNumber;
use CetechDeliveryEngine\Application\Shipment\DeliveryLabelQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\DeliveryLabelPage;

/**
 * Printable parcel labels for staff.
 *
 * With `enable_delivery_labels` off (the default) there is no button and no label page. Needs
 * shipment records, because a label belongs to a shipment. It stores nothing.
 */
final class DeliveryLabelsModule implements PluginModule {

	public const SWITCH = 'enable_delivery_labels';

	public function id(): string {
		return 'delivery_labels';
	}

	public static function is_on( FeatureFlags $flags ): bool {
		return $flags->is_enabled( self::SWITCH ) && $flags->is_enabled( 'enable_shipment_records' );
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton(
			DeliveryLabelPage::class,
			static fn ( ServiceContainer $c ): DeliveryLabelPage => new DeliveryLabelPage(
				new DeliveryLabelQuery( $c->get( ShipmentRepositoryInterface::class ), $c->get( ShipmentWorkspaceQuery::class ) ),
				new ContactNumber()
			)
		);
	}

	public function boot( ServiceContainer $container ): void {
		$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : null;
		if ( null === $flags || ! self::is_on( $flags ) || ! is_admin() ) {
			return;
		}
		$container->get( DeliveryLabelPage::class )->register();
	}
}
