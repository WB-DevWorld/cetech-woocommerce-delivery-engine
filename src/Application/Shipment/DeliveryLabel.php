<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;

/**
 * What one parcel label can say. The page decides which parts are printed.
 */
final class DeliveryLabel {

	/**
	 * @param list<ShipmentItem> $items
	 * @param float|null         $unpaid_amount What the whole order still has to pay, or null when its payment is confirmed.
	 */
	public function __construct(
		public readonly Shipment $shipment,
		public readonly string $order_number,
		public readonly string $customer_label,
		public readonly DeliveryContact $contact,
		public readonly array $items,
		public readonly ?float $unpaid_amount
	) {
	}

	/**
	 * Who gets the parcel, name first. A pickup has no delivery address, so only the name on the order.
	 *
	 * @return list<string>
	 */
	public function recipient_lines(): array {
		return $this->shipment->isPickup() || [] === $this->contact->address_lines
			? [ $this->customer_label ]
			: $this->contact->address_lines;
	}
}
