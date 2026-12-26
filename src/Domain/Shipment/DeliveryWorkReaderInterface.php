<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Shipment;

/**
 * Reads open shipments by the step staff do next, not by status alone.
 */
interface DeliveryWorkReaderInterface {

	/**
	 * How many open shipments are in each list.
	 *
	 * @return array<string, int> Keyed by DeliveryJourney::OPEN_STAGES. Every list is present.
	 */
	public function counts(): array;

	/**
	 * Shipment ids of these lists: problems first, then the oldest.
	 *
	 * @param list<string> $stages Values of DeliveryJourney::OPEN_STAGES.
	 *
	 * @return list<int>
	 */
	public function ids( array $stages, int $limit, int $offset = 0 ): array;

	/**
	 * Which of these shipments staff recorded as packed since their last change of status.
	 *
	 * @param list<int> $shipment_ids
	 *
	 * @return list<int>
	 */
	public function packed( array $shipment_ids ): array;
}
