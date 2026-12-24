<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Rules;

use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;

/** The rule set's areas, as the engine's area matcher reads them. */
final class RuleSetAreas implements DestinationZoneRepositoryInterface {

	use ReadOnlyRows;

	public function __construct( private readonly RuleSet $rules ) {
	}

	public function findById( int $id ): ?array {
		return $this->rules->zones()[ $id ] ?? null;
	}

	public function findByCode( string $code ): ?array {
		foreach ( $this->rules->zones() as $zone ) {
			if ( $zone['internal_code'] === $code ) {
				return $zone;
			}
		}

		return null;
	}

	public function list( array $criteria = [] ): array {
		return array_values( $this->rules->zones() );
	}

	public function page_after( int $after_id, int $limit = 100, array $criteria = [] ): array {
		return array_slice( array_values( array_filter( $this->rules->zones(), static fn ( array $zone ): bool => $zone['id'] > $after_id ) ), 0, $limit );
	}

	public function count_all(): int {
		return count( $this->rules->zones() );
	}
}
