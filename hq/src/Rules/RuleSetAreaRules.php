<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Rules;

use CetechDeliveryEngine\Domain\Zone\DestinationRuleRepositoryInterface;

/** The address rules of the rule set's areas, as the engine's area matcher reads them. */
final class RuleSetAreaRules implements DestinationRuleRepositoryInterface {

	public function __construct( private readonly RuleSet $rules ) {
	}

	public function listByZoneId( int $zone_id ): array {
		return $this->rules->zone_rules( $zone_id );
	}

	public function list( int $limit = 500 ): array {
		$rows = [];
		foreach ( array_keys( $this->rules->zones() ) as $zone_id ) {
			array_push( $rows, ...$this->rules->zone_rules( $zone_id ) );
		}

		return array_slice( $rows, 0, $limit );
	}

	public function count_all(): int {
		return count( $this->list( PHP_INT_MAX ) );
	}

	public function deleteByZoneId( int $zone_id ): bool {
		throw new \LogicException( 'A published rule set is read only.' );
	}

	public function replaceForZone( int $zone_id, array $rules ): bool {
		throw new \LogicException( 'A published rule set is read only.' );
	}
}
