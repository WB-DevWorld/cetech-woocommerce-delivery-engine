<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Pickup;

/** The collection day one order holds at one Pickup Location. */
final class PickupReservation {

	/**
	 * @param \DateTimeImmutable|null $held_until End of the hold of an unconfirmed order; null once confirmed.
	 */
	public function __construct(
		public readonly int $order_id,
		public readonly int $location_id,
		public readonly string $date,
		public readonly bool $held = true,
		public readonly ?\DateTimeImmutable $held_until = null
	) {
		if ( $order_id < 1 || $location_id < 1 || ! PickupSchedule::is_date( $date ) ) {
			throw new \InvalidArgumentException( 'Invalid pickup reservation.' );
		}
	}

	public function counts( \DateTimeImmutable $now ): bool {
		return $this->held && ( null === $this->held_until || $this->held_until > $now );
	}
}
