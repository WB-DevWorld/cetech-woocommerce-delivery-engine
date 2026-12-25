<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Shipment\Shipment;

/**
 * Labels for the shipments that were asked for, and those that get none.
 */
final class DeliveryLabels {

	/**
	 * @param list<DeliveryLabel> $labels
	 * @param list<Shipment>      $refused Cancelled, or their order was cancelled, refunded or removed.
	 */
	public function __construct(
		public readonly array $labels,
		public readonly array $refused
	) {
	}
}
