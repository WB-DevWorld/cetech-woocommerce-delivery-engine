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

	/**
	 * @param bool|null        $deliveries Whether deliveries are available. Null: staff have not chosen yet, which counts as no.
	 * @param array<int, bool> $areas      Another choice for some Delivery Areas, by area id. The others follow $deliveries.
	 */
	public function __construct( public string $date, public string $name, public ?bool $deliveries = null, public bool $closes_pickup = false, public array $areas = [] ) {
		if ( ! PickupSchedule::is_date( $date ) || '' === trim( $name ) || mb_strlen( $name ) > self::NAME_MAX ) {
			throw new \InvalidArgumentException( 'A holiday needs a date and a short name.' );
		}
	}

	/** The choice for an area, or for the shop when the area has none of its own. */
	public function delivers( ?int $delivery_area_id = null ): bool {
		return $this->areas[ $delivery_area_id ?? 0 ] ?? true === $this->deliveries;
	}

	public static function from_array( mixed $row ): ?self {
		if ( ! is_array( $row ) || ! is_string( $row['date'] ?? null ) || ! is_string( $row['name'] ?? null ) ) {
			return null;
		}
		try {
			return new self( $row['date'], $row['name'], is_bool( $row['deliveries'] ?? null ) ? $row['deliveries'] : null, true === ( $row['closes_pickup'] ?? false ), self::areas( $row['areas'] ?? null ) );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	/** @return array<int, bool> */
	private static function areas( mixed $saved ): array {
		return array_filter( is_array( $saved ) ? $saved : [], static fn ( mixed $delivers, int|string $area ): bool => is_bool( $delivers ) && is_int( $area ) && $area > 0, ARRAY_FILTER_USE_BOTH );
	}

	/** @return array{date: string, name: string, deliveries: bool|null, closes_pickup: bool, areas?: array<int, bool>} */
	public function to_array(): array {
		return [ 'date' => $this->date, 'name' => $this->name, 'deliveries' => $this->deliveries, 'closes_pickup' => $this->closes_pickup ] + ( [] === $this->areas ? [] : [ 'areas' => $this->areas ] );
	}
}
