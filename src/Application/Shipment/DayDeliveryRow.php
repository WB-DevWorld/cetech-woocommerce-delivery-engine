<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;

/**
 * One delivery on the staff page for a day.
 */
final class DayDeliveryRow {

	/**
	 * @param DeliveryContact|null $contact       Null when the order no longer exists.
	 * @param int                  $area_id       0 when the shipment has no Delivery Area.
	 * @param list<ShipmentItem>   $items
	 * @param string               $promised_to   Last promised day as Y-m-d, or empty without a fixed day.
	 * @param string               $ordered_on    Day of the order as Y-m-d, or empty.
	 * @param float|null           $unpaid_amount What the whole order still has to pay, or null when its payment is confirmed.
	 */
	public function __construct(
		public readonly Shipment $shipment,
		public readonly string $order_number,
		public readonly ?string $order_edit_url,
		public readonly string $customer_label,
		public readonly ?DeliveryContact $contact,
		public readonly int $area_id,
		public readonly string $area_label,
		public readonly array $items,
		public readonly string $promised_to,
		public readonly string $ordered_on,
		public readonly ?float $unpaid_amount
	) {
	}
}
