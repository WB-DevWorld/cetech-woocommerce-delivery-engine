<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\OrderDelivery;

/**
 * One Delivery Engine shipping line as WooCommerce charged it: the customer-paid figures are the
 * line's own total and tax, never a recalculation.
 */
final class OrderShippingLine {

	public function __construct(
		public readonly int $id,
		public readonly ?string $group_id,
		public readonly string $title,
		public readonly string $total,
		public readonly string $total_tax
	) {
	}
}
