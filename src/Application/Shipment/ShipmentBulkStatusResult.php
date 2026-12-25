<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

final class ShipmentBulkStatusResult {

	/**
	 * @param list<string> $failures One sentence for each shipment that was not changed.
	 */
	public function __construct(
		public readonly int $changed,
		public readonly int $unchanged,
		public readonly array $failures
	) {
	}
}
