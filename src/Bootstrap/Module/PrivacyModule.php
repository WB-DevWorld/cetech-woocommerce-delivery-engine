<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsEraser;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsRetention;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Privacy\WpdbDeliveryRecordStore;
use CetechDeliveryEngine\Presentation\Privacy\DeletedOrderHooks;
use CetechDeliveryEngine\Presentation\Privacy\PersonalDataHooks;
use CetechDeliveryEngine\Support\Logger;

/**
 * Exports and erases customer details in delivery records, and clears the records of deleted orders; see docs/operations/SECURITY_AND_PRIVACY.md.
 *
 * No switch: details written while a feature was on must be erasable after it is turned off. By age
 * nothing is removed until an administrator chooses a keep time (DeliveryDetailsRetention).
 */
final class PrivacyModule implements PluginModule {

	public function id(): string {
		return 'privacy';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton(
			DeliveryDetailsEraser::class,
			static fn ( ServiceContainer $c ): DeliveryDetailsEraser => new DeliveryDetailsEraser( new WpdbDeliveryRecordStore(), new DeliveryDetailsRetention(), $c->get( Logger::class ) )
		);
		$container->singleton(
			DeletedOrderHooks::class,
			static fn ( ServiceContainer $c ): DeletedOrderHooks => new DeletedOrderHooks( new WpdbDeliveryRecordStore(), $c->get( Logger::class ) )
		);
		$container->singleton(
			PersonalDataHooks::class,
			static fn ( ServiceContainer $c ): PersonalDataHooks => new PersonalDataHooks( $c->get( DeliveryDetailsEraser::class ), $c->get( ShipmentRepositoryInterface::class ), new OrderDeliverySnapshotReader() )
		);
	}

	public function boot( ServiceContainer $container ): void {
		$container->get( DeletedOrderHooks::class )->register();
		$container->get( PersonalDataHooks::class )->register();
	}
}
