<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Application\Order\OrderDeliveryLineSnapshot;
use CetechDeliveryEngine\Application\Order\OrderDeliveryPackageSnapshot;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;

/**
 * Historical order facts the planner may consume. No current configuration.
 */
final class HistoricalOrderShipmentContext {

	/**
	 * @param list<HistoricalShipmentLineContext> $lines
	 * @param list<HistoricalShippingLineContext> $shipping_lines
	 * @param bool $record_pickups Whether the shop records pickups now (`enable_pickup_collection`).
	 * @param FeeArrangement|null $fee What was agreed about a delivery fee that had no price at checkout.
	 */
	public function __construct(
		public readonly int $order_id,
		public readonly string $order_number,
		public readonly ?OrderDeliveryPackageSnapshot $package,
		public readonly bool $package_meta_present,
		public readonly bool $package_unreadable,
		public readonly array $lines,
		public readonly array $shipping_lines,
		public readonly bool $record_pickups = false,
		public readonly ?FeeArrangement $fee = null
	) {
	}

	/** Whether this group was ordered while its delivery fee was still to be agreed. */
	public function is_fee_after_order( string $group_id ): bool {
		foreach ( $this->shipping_lines as $line ) {
			if ( $line->fee_after_order && $line->group_id === $group_id ) {
				return true;
			}
		}

		return false;
	}

	public function has_delivery_engine_snapshot(): bool {
		if ( $this->package_meta_present || null !== $this->package ) {
			return true;
		}

		foreach ( $this->lines as $line ) {
			if ( $line->has_snapshot ) {
				return true;
			}
		}

		return false;
	}
}
