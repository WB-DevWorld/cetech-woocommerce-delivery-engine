<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Returns;

/** One product line of a return. */
final class ReturnItem {

	/** @param int|null $received Null until the goods arrived; 0 means that nothing of this line came back. */
	public function __construct(
		public readonly int $order_item_id,
		public readonly string $name,
		public readonly int $quantity,
		public readonly ?int $received = null,
		public readonly ?ItemCondition $condition = null
	) {
		if ( $order_item_id < 1 || $quantity < 1 || ( null !== $received && ( $received < 0 || $received > $quantity ) ) ) {
			throw new \InvalidArgumentException( 'A returned item needs an order line and a possible quantity.' );
		}
	}

	/** What still counts as returned: what arrived, or what is expected while nothing is recorded. */
	public function counted(): int {
		return $this->received ?? $this->quantity;
	}
}
