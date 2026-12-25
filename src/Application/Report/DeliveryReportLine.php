<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Report;

use CetechDeliveryEngine\Domain\Report\DeliveryMoney;

/** One order of the report, so staff can check the figures against their orders. */
final class DeliveryReportLine {

	public int $deliveries = 0;

	public int $late = 0;

	public int $failed = 0;

	public function __construct(
		public readonly int $order_id,
		public readonly string $placed_on,
		public readonly string $status,
		public readonly string $currency,
		public readonly DeliveryMoney $money
	) {
	}
}
