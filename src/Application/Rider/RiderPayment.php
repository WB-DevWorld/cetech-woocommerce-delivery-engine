<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Rider;

/** What the rider has to do about money at the door. */
final class RiderPayment {

	/** Nothing to collect: paid, or free. */
	public const PAID = 'paid';

	/** Pay on delivery, with an amount still open. */
	public const COLLECT = 'collect';

	/** Not paid, and not a pay-on-delivery order either. Only the shop can say what to do. */
	public const ASK_SHOP = 'ask_shop';

	public function __construct(
		public readonly string $state,
		public readonly float $due,
		public readonly string $currency
	) {
	}

	public function must_collect(): bool {
		return self::COLLECT === $this->state;
	}
}
