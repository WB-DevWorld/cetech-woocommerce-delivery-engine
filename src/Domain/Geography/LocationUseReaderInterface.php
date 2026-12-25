<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Geography;

/**
 * Which canonical locations the shop's Delivery Areas point at.
 */
interface LocationUseReaderInterface {

	/**
	 * Roots, selected places and exceptions of every coverage group, inactive ones included.
	 *
	 * @return list<int>
	 */
	public function used_location_ids(): array;
}
