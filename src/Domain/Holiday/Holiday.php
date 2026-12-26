<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Holiday;

use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;

/**
 * One holiday on one date, with what the shop does that day.
 *
 * The same holiday next year is another entry, because staff choose again each year.
 */
final readonly class Holiday {

	public const NAME_MAX = 80;

	/** @param bool|null $deliveries Whether deliveries are available. Null: staff have not chosen yet, which counts as no. */
	public function __construct( public string $date, public string $name, public ?bool $deliveries = null, public bool $closes_pickup = false ) {
		if ( ! PickupSchedule::is_date( $date ) || '' === trim( $name ) || mb_strlen( $name ) > self::NAME_MAX ) {
			throw new \InvalidArgumentException( 'A holiday needs a date and a short name.' );
		}
	}

	public static function from_array( mixed $row ): ?self {
		if ( ! is_array( $row ) || ! is_string( $row['date'] ?? null ) || ! is_string( $row['name'] ?? null ) ) {
			return null;
		}
		try {
			return new self( $row['date'], $row['name'], is_bool( $row['deliveries'] ?? null ) ? $row['deliveries'] : null, true === ( $row['closes_pickup'] ?? false ) );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	/** @return array{date: string, name: string, deliveries: bool|null, closes_pickup: bool} */
	public function to_array(): array {
		return [ 'date' => $this->date, 'name' => $this->name, 'deliveries' => $this->deliveries, 'closes_pickup' => $this->closes_pickup ];
	}
}
