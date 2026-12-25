<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Rider;

use CetechDeliveryEngine\Application\Shipment\DeliveryContact;
use CetechDeliveryEngine\Domain\Rider\RiderDelivery;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;

/** One delivery as its rider may see it. */
final class RiderStop {

	/** On the way: address, phone and buttons. */
	public const OPEN = 'open';

	/** Still at the shop, or stopped by it: the order number only. */
	public const WAITING = 'waiting';

	/** The order was cancelled or refunded, or no longer exists. */
	public const CALLED_OFF = 'called_off';

	/** Delivered today: the order number and the cash only. */
	public const DONE = 'done';

	/**
	 * @param DeliveryContact|null $contact  Only for an open stop; null otherwise.
	 * @param RiderPayment|null    $payment  Only for an open stop; null otherwise.
	 * @param list<ShipmentItem>   $items    Only for an open stop; empty otherwise.
	 * @param bool                 $parts    Whether the order comes in more than one delivery.
	 */
	public function __construct(
		public readonly string $state,
		public readonly Shipment $shipment,
		public readonly RiderDelivery $record,
		public readonly string $order_number,
		public readonly ?DeliveryContact $contact = null,
		public readonly ?RiderPayment $payment = null,
		public readonly array $items = [],
		public readonly bool $parts = false
	) {
	}
}
