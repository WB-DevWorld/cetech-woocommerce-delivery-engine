<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Application\Rider\RiderDeliveryService;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

/**
 * Reads what goes on parcel labels. Name, address and phone come from the WooCommerce order each
 * time and are not stored, so a label is as current as the moment it is printed.
 */
final class DeliveryLabelQuery {

	/** Orders are loaded for every label, so the number is bounded. */
	public const LIMIT = 100;

	public function __construct(
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentWorkspaceQuery $workspace
	) {
	}

	/**
	 * @param list<int> $shipment_ids Labels keep this order. Unknown ids are left out.
	 */
	public function for_shipments( array $shipment_ids ): DeliveryLabels {
		$ids     = array_slice( array_values( array_unique( $shipment_ids ) ), 0, self::LIMIT );
		$found   = [] === $ids ? [] : $this->shipments->findByIds( $ids );
		$orders  = $this->workspace->orders_for( array_values( $found ) );
		$items   = $this->shipments->findItemsByShipmentIds( array_keys( $found ) );
		$labels  = [];
		$refused = [];

		foreach ( $ids as $id ) {
			$shipment = $found[ $id ] ?? null;

			if ( null === $shipment ) {
				continue;
			}

			$order = $orders[ $shipment->order_id ] ?? null;

			if ( null === $order || ShipmentStatus::Cancelled === $shipment->status || in_array( $order->get_status(), RiderDeliveryService::DEAD_ORDERS, true ) ) {
				$refused[] = $shipment;
				continue;
			}

			$labels[] = new DeliveryLabel(
				$shipment,
				$this->workspace->order_number( $shipment, $order ),
				$this->workspace->customer_label( $order ),
				DeliveryContact::from_order( $order ),
				$items[ $id ] ?? [],
				DayDeliveriesQuery::unpaid_amount( $order )
			);
		}

		return new DeliveryLabels( $labels, $refused );
	}
}
