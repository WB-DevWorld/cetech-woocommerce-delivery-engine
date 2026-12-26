<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;

/**
 * One shipment aggregate plus WooCommerce order context for the staff detail screen.
 */
final class ShipmentWorkspaceDetail {

	/**
	 * @param list<ShipmentItem>                                                    $items
	 * @param list<ShipmentEvent>                                                   $events
	 * @param array<int, array{name: string, sku: string, variation_id: int|null}> $order_item_facts
	 * @param float|null $unpaid_amount What the whole order still has to pay, or null when nothing is open or the order is gone.
	 * @param array<int, int> $quantities_now What the order has now of each shipment item, refunds taken off, where that differs. Keyed by order item.
	 * @param list<string>    $not_on_a_shipment Goods on the order that none of its shipments holds, such as "1 × Tape".
	 * @param string     $order_status  WooCommerce's status without "wc-", or empty when the order is gone.
	 */
	public function __construct(
		public readonly Shipment $shipment,
		public readonly array $items,
		public readonly array $events,
		public readonly string $order_number,
		public readonly ?string $order_edit_url,
		public readonly string $customer_label,
		public readonly array $order_item_facts,
		public readonly ?DeliveryContact $contact = null,
		public readonly ?float $unpaid_amount = null,
		public readonly string $order_status = '',
		public readonly bool $cash_on_delivery = false,
		public readonly bool $has_email = false,
		public readonly array $quantities_now = [],
		public readonly array $not_on_a_shipment = []
	) {
	}
}
