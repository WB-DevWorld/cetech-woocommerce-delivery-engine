<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\FeeAfterOrder;

/** Where the agreement about the delivery fee of one order stands. */
enum FeeStatus: string {

	/** The order is placed. Staff still have to name a fee. */
	case WaitingForOffer = 'waiting_for_offer';

	/** The customer was sent a fee and has not answered. */
	case Offered = 'offered';

	/** The customer agreed, and the fee is not paid yet. */
	case Accepted = 'accepted';

	/** The fee is paid, or is collected with the goods. The delivery can go out. */
	case Settled = 'settled';

	/** The customer collects the goods instead. */
	case Collecting = 'collecting';

	/** The customer wants neither the delivery nor to collect. Staff decide about the money. */
	case Declined = 'declined';

	/** The order itself was cancelled or refunded. */
	case Closed = 'closed';

	/** A delivery may only be prepared once the fee is settled. */
	public function holds_delivery(): bool {
		return self::Settled !== $this;
	}
}
