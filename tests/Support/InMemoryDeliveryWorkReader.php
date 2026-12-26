<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support;

use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Domain\Shipment\DeliveryWorkReaderInterface;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

/**
 * The rule of WpdbDeliveryWorkReader without its SQL, read from the history itself.
 */
final class InMemoryDeliveryWorkReader implements DeliveryWorkReaderInterface {

	public function __construct( private readonly ShipmentRepositoryInterface $shipments ) {
	}

	public function counts(): array {
		$counts = array_fill_keys( DeliveryJourney::OPEN_STAGES, 0 );
		foreach ( $this->all() as $shipment ) {
			$stage = $this->journey( $shipment )->stage;
			if ( isset( $counts[ $stage ] ) ) {
				++$counts[ $stage ];
			}
		}

		return $counts;
	}

	public function ids( array $stages, int $limit, int $offset = 0 ): array {
		$found = array_filter( $this->all(), fn ( Shipment $shipment ): bool => in_array( $this->journey( $shipment )->stage, array_intersect( DeliveryJourney::OPEN_STAGES, $stages ), true ) );
		usort(
			$found,
			fn ( Shipment $a, Shipment $b ): int => [ DeliveryJourney::STAGE_PROBLEM !== $this->journey( $a )->stage, $a->id ] <=> [ DeliveryJourney::STAGE_PROBLEM !== $this->journey( $b )->stage, $b->id ]
		);

		return array_slice( array_map( static fn ( Shipment $shipment ): int => $shipment->id, $found ), $offset, $limit );
	}

	public function packed( array $shipment_ids ): array {
		return array_values( array_filter( $shipment_ids, fn ( int $id ): bool => null !== $this->shipments->findById( $id ) && DeliveryJourney::is_packed( $this->shipments->findById( $id ), $this->shipments->findEvents( $id ) ) ) );
	}

	private function journey( Shipment $shipment ): DeliveryJourney {
		return DeliveryJourney::from_history( $shipment, $this->shipments->findEvents( $shipment->id ) );
	}

	/** @return list<Shipment> */
	private function all(): array {
		return $this->shipments->list( [], 1, 500 )->items;
	}
}
