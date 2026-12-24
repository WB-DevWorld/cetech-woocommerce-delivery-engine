<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Pickup;

/** One planned collection day, with the opening hours that applied when it was given out. */
final class PickupCollectionDay {

	public function __construct(
		public readonly string $date,
		public readonly string $timezone,
		public readonly ?string $opens = null,
		public readonly ?string $closes = null
	) {
		if ( ! PickupSchedule::is_date( $date ) || ( null === $opens ) !== ( null === $closes )
			|| ( null !== $opens && ( ! PickupSchedule::is_time( $opens ) || ! PickupSchedule::is_time( $closes ) ) ) ) {
			throw new \InvalidArgumentException( 'Invalid collection day.' );
		}
		new \DateTimeZone( $timezone );
	}

	/** @return array<string, string|null> */
	public function to_array(): array {
		return [ 'date' => $this->date, 'timezone' => $this->timezone, 'opens' => $this->opens, 'closes' => $this->closes ];
	}

	/** @param array<string, mixed> $data */
	public static function from_array( array $data ): ?self {
		try {
			return new self( (string) ( $data['date'] ?? '' ), (string) ( $data['timezone'] ?? '' ), $data['opens'] ?? null, $data['closes'] ?? null );
		} catch ( \Throwable ) {
			return null;
		}
	}
}
