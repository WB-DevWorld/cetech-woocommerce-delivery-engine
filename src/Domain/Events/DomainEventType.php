<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Events;

/**
 * Public event types (docs/api/EVENTS.md). Each one states a fact the Delivery Engine has already
 * recorded, and nothing beyond it: no type means "paid", "ready" or "collected", and a status is
 * reported only as the shipment history holds it.
 */
enum DomainEventType: string {

	case OrderDeliveryFrozen     = 'order.delivery_frozen';
	case ShipmentCreated         = 'shipment.created';
	case ShipmentStatusChanged   = 'shipment.status_changed';
	case ShipmentTrackingUpdated = 'shipment.tracking_updated';
	case ShipmentEstimateUpdated = 'shipment.estimate_updated';
	case ConfigurationChanged    = 'configuration.changed';
	case CheckoutPaused          = 'checkout.paused';
	case CheckoutPauseUpdated    = 'checkout.pause_updated';
	case CheckoutResumed         = 'checkout.resumed';

	/**
	 * @return list<string>
	 */
	public static function values(): array {
		return array_map( static fn ( self $type ): string => $type->value, self::cases() );
	}
}
