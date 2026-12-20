<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\Shipments;

/**
 * Read-only ordering of shipment records by `updated_at, id`, for the changed-since list.
 *
 * It returns positions only (id and the `updated_at` it was ordered by). The records themselves
 * are always loaded through ShipmentRepositoryInterface, so there is one hydration path.
 */
interface ShipmentChangeFeed {

	/**
	 * @param string|null $since UTC `Y-m-d H:i:s`, inclusive; null counts every shipment.
	 */
	public function count( ?string $since ): int;

	/**
	 * Positions in `updated_at ASC, id ASC` order. With `$after`, the rows strictly after that
	 * position (keyset paging, `$offset` ignored); without it, `$offset` rows are skipped.
	 *
	 * @return list<array{id: int, updated_at: string}>
	 */
	public function positions( ?string $since, ?ShipmentChangeCursor $after, int $offset, int $limit ): array;
}
