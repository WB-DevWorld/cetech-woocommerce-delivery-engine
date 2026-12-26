<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Shipment\DeliveryWorkReaderInterface;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

/**
 * The open work of the shop's delivery staff, by what has to be done next.
 */
final class DeliveryWorkQuery {

	public const PER_PAGE = 20;

	public function __construct(
		private readonly DeliveryWorkReaderInterface $reader,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentWorkspaceQuery $workspace,
		private readonly OrderFinder $orders = new OrderFinder()
	) {
	}

	/**
	 * @return array<string, int> Keyed by DeliveryJourney::OPEN_STAGES.
	 */
	public function counts(): array {
		return $this->reader->counts();
	}

	/**
	 * @param list<string> $stages
	 *
	 * @return list<DeliveryWorkRow>
	 */
	public function page( array $stages, int $page ): array {
		return $this->rows( $this->in_order( $this->reader->ids( $stages, self::PER_PAGE, ( max( 1, $page ) - 1 ) * self::PER_PAGE ) ) );
	}

	/**
	 * Finds shipments by order number, shipment number, tracking number, customer's name or phone number,
	 * finished ones included.
	 *
	 * @return array{rows: list<DeliveryWorkRow>, total: int, order_ids: list<int>} The orders are there also when they have no shipment.
	 */
	public function search( string $search, int $page ): array {
		$orders = $this->orders->ids( $search );
		$found  = $this->shipments->list( [ 'search' => $search, 'search_order_ids' => $orders ], $page, self::PER_PAGE );

		return [ 'rows' => $this->rows( $found->items ), 'total' => $found->total, 'order_ids' => $orders ];
	}

	/**
	 * The first shipment of these lists that is not this one.
	 *
	 * @param list<string> $stages
	 */
	public function next( array $stages, int $not_this ): ?DeliveryWorkRow {
		$ids = array_values( array_diff( $this->reader->ids( $stages, 2 ), [ $not_this ] ) );

		return $this->rows( $this->in_order( array_slice( $ids, 0, 1 ) ) )[0] ?? null;
	}

	/**
	 * @param list<Shipment> $shipments
	 *
	 * @return array<int, DeliveryJourney> Keyed by shipment id.
	 */
	public function journeys( array $shipments ): array {
		$packed   = $this->reader->packed( array_map( static fn ( Shipment $shipment ): int => $shipment->id, $shipments ) );
		$journeys = [];

		foreach ( $shipments as $shipment ) {
			$journeys[ $shipment->id ] = DeliveryJourney::of( $shipment, in_array( $shipment->id, $packed, true ) );
		}

		return $journeys;
	}

	/**
	 * @param list<int> $ids
	 *
	 * @return list<Shipment>
	 */
	private function in_order( array $ids ): array {
		$found = $this->shipments->findByIds( $ids );

		return array_values( array_filter( array_map( static fn ( int $id ): ?Shipment => $found[ $id ] ?? null, $ids ) ) );
	}

	/**
	 * @param list<Shipment> $shipments
	 *
	 * @return list<DeliveryWorkRow>
	 */
	private function rows( array $shipments ): array {
		if ( [] === $shipments ) {
			return [];
		}

		$journeys = $this->journeys( $shipments );
		$orders   = $this->workspace->orders_for( $shipments );
		$items    = $this->shipments->findItemsByShipmentIds( array_keys( $journeys ) );
		$rows     = [];

		foreach ( $shipments as $shipment ) {
			$order  = $orders[ $shipment->order_id ] ?? null;
			$rows[] = new DeliveryWorkRow(
				$shipment,
				$journeys[ $shipment->id ],
				$this->workspace->order_number( $shipment, $order ),
				$this->workspace->customer_label( $order ),
				null === $order ? null : DeliveryContact::from_order( $order ),
				$items[ $shipment->id ] ?? [],
				null === $order ? null : DayDeliveriesQuery::unpaid_amount( $order )
			);
		}

		return $rows;
	}
}
