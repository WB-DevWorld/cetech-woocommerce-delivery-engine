<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Rider;

/** One delivery given to a rider, and the cash the rider says they collected for it. */
final class RiderDelivery {

	/**
	 * @param string|null $cash_due       What was still to pay when the rider recorded the cash; null before that.
	 * @param string|null $cash_collected Decimal string; null means not recorded, which is not the same as 0.
	 * @param string|null $handed_in_at   UTC time at which staff confirmed they received the cash.
	 */
	public function __construct(
		public readonly int $shipment_id,
		public readonly int $rider_id,
		public readonly string $currency_code,
		public readonly ?string $cash_due,
		public readonly ?string $cash_collected,
		public readonly ?string $cash_recorded_at,
		public readonly ?string $handed_in_at
	) {
	}

	/** Cash that should still be in the rider's pocket. */
	public function cash_held(): float {
		return null === $this->handed_in_at ? (float) $this->cash_collected : 0.0;
	}

	public function short_by(): float {
		return null === $this->cash_collected ? 0.0 : max( 0.0, round( (float) $this->cash_due - (float) $this->cash_collected, 6 ) );
	}
}
