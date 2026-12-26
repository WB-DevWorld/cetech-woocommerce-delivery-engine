<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;

/**
 * One shipment in the list of delivery work.
 */
final class DeliveryWorkRow {

	/**
	 * @param DeliveryContact|null $contact Null when the order no longer exists.
	 * @param list<ShipmentItem>   $items
	 */
	public function __construct(
		public readonly Shipment $shipment,
		public readonly DeliveryJourney $journey,
		public readonly string $order_number,
		public readonly string $customer_label,
		public readonly ?DeliveryContact $contact,
		public readonly array $items,
		public readonly ?float $unpaid_amount
	) {
	}
}
