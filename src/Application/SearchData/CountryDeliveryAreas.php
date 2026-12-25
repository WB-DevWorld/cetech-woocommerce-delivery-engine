<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\SearchData;

use CetechDeliveryEngine\Domain\Coverage\CoverageGroup;
use CetechDeliveryEngine\Domain\Coverage\CoverageGroupRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\CoverageMembership;
use CetechDeliveryEngine\Domain\Enum\CoverageMode;
use CetechDeliveryEngine\Domain\Enum\DestinationRuleType;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocation;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\LocationAncestry;
use CetechDeliveryEngine\Domain\Zone\DestinationRuleRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;

/**
 * Which Delivery Areas serve a country, and whether some of them together reach every address in it.
 *
 * Follows DestinationZoneMatcher, but asks about a whole country instead of one address. When it
 * cannot be sure, the answer is no.
 */
final class CountryDeliveryAreas {

	private const MAX_CHILDREN = 250;

	/** @var array<int, array{priority: int, fallback: bool, groups: list<CoverageGroup>, countries: list<string>, only_country: bool, any_country: bool}>|null */
	private ?array $areas = null;

	/** @var array<int, CanonicalLocation> */
	private array $locations = [];

	public function __construct(
		private DestinationZoneRepositoryInterface $zones,
		private DestinationRuleRepositoryInterface $rules,
		private CoverageGroupRepositoryInterface $coverage,
		private CanonicalLocationRepositoryInterface $location_repository
	) {
	}

	/** @return list<string> Countries that a Delivery Area names. */
	public function countries(): array {
		$codes = [];

		foreach ( $this->areas() as $area ) {
			$codes = [ ...$codes, ...$area['countries'] ];
		}

		return array_values( array_unique( $codes ) );
	}

	/** @return list<int> Every area that can match an address in the country. "Everywhere else" counts only when no other area does. */
	public function serving( string $country ): array {
		$serving  = [];
		$fallback = [];

		foreach ( $this->areas() as $id => $area ) {
			if ( $area['fallback'] ) {
				$fallback[] = $id;
			} elseif ( $area['any_country'] || in_array( $country, $area['countries'], true ) ) {
				$serving[] = $id;
			}
		}

		// The matcher keeps the last one it reads.
		return [] !== $serving ? $serving : array_slice( $fallback, -1 );
	}

	public function priority( int $area_id ): int {
		return $this->areas()[ $area_id ]['priority'] ?? PHP_INT_MAX;
	}

	/**
	 * Does every address in the country fall in at least one of these areas?
	 *
	 * @param list<int> $area_ids
	 */
	public function cover_country( string $country, array $area_ids ): bool {
		$groups = [];

		foreach ( array_intersect( $this->serving( $country ), $area_ids ) as $id ) {
			$area = $this->areas()[ $id ];

			if ( $area['fallback'] || ( $area['only_country'] && in_array( $area['countries'], [ [], [ $country ] ], true ) ) ) {
				return true;
			}

			$groups = [ ...$groups, ...$area['groups'] ];
		}

		// A group limited to postcodes never covers a place as a whole.
		$groups = array_values( array_filter( $groups, static fn ( CoverageGroup $group ): bool => ! self::has_active_postcodes( $group ) ) );
		$root   = [] === $groups ? null : $this->location_repository->find_country( $country );

		return $root instanceof CanonicalLocation && $this->cover_place( $root, $groups );
	}

	/** @param list<CoverageGroup> $groups */
	private function cover_place( CanonicalLocation $place, array $groups ): bool {
		$gaps = [];

		foreach ( $groups as $group ) {
			$missing = $this->places_left_out( $place, $group );

			if ( [] === $missing ) {
				return true;
			}

			if ( null !== $missing ) {
				$gaps[] = $missing;
			}
		}

		foreach ( $gaps as $missing ) {
			if ( $this->cover_all( $missing, $groups ) ) {
				return true;
			}
		}

		if ( ! $place->isCountry() ) {
			return false;
		}

		// No single area holds the country: look whether each region has its own.
		$children = $this->location_repository->list_children( $place->id, null, self::MAX_CHILDREN );

		return [] !== $children && count( $children ) < self::MAX_CHILDREN && $this->cover_all( $children, $groups );
	}

	/**
	 * @param list<CanonicalLocation> $places
	 * @param list<CoverageGroup>     $groups
	 */
	private function cover_all( array $places, array $groups ): bool {
		foreach ( $places as $place ) {
			if ( ! $this->cover_place( $place, $groups ) ) {
				return false;
			}
		}

		return true;
	}

	/** @return list<CanonicalLocation>|null Places inside $place that the group excludes; null when it does not hold $place at all. */
	private function places_left_out( CanonicalLocation $place, CoverageGroup $group ): ?array {
		$root = $this->locations[ $group->root_location_id ] ?? null;

		if ( null === $root || ! LocationAncestry::is_self_or_descendant( $place, $root ) ) {
			return null;
		}

		if ( CoverageMode::SelectedDescendants === $group->mode && ! $this->inside_any( $place, $this->members( $group, CoverageMembership::Include ) ) ) {
			return null;
		}

		$excluded = $this->members( $group, CoverageMembership::Exclude );

		if ( $this->inside_any( $place, $excluded ) ) {
			return null;
		}

		return array_values( array_filter( $excluded, static fn ( CanonicalLocation $member ): bool => LocationAncestry::is_self_or_descendant( $member, $place ) ) );
	}

	/** @param list<CanonicalLocation> $containers */
	private function inside_any( CanonicalLocation $place, array $containers ): bool {
		foreach ( $containers as $container ) {
			if ( LocationAncestry::is_self_or_descendant( $place, $container ) ) {
				return true;
			}
		}

		return false;
	}

	/** @return list<CanonicalLocation> */
	private function members( CoverageGroup $group, CoverageMembership $membership ): array {
		$found = [];

		foreach ( $group->members_of( $membership ) as $member ) {
			if ( isset( $this->locations[ $member->location_id ] ) ) {
				$found[] = $this->locations[ $member->location_id ];
			}
		}

		return $found;
	}

	private static function has_active_postcodes( CoverageGroup $group ): bool {
		foreach ( $group->postcodes as $postcode ) {
			if ( RecordStatus::Active === $postcode->status ) {
				return true;
			}
		}

		return false;
	}

	/** @return array<int, array{priority: int, fallback: bool, groups: list<CoverageGroup>, countries: list<string>, only_country: bool, any_country: bool}> */
	private function areas(): array {
		if ( null !== $this->areas ) {
			return $this->areas;
		}

		$rows  = [];
		$after = 0;

		do {
			$page = $this->zones->page_after( $after, 100, [ 'status' => RecordStatus::Active->value ] );

			foreach ( $page as $row ) {
				$id    = (int) ( $row['id'] ?? 0 );
				$after = max( $after, $id );

				if ( $id > 0 ) {
					$rows[ $id ] = $row;
				}
			}
		} while ( 100 === count( $page ) );

		$groups = [];
		$places = [];

		foreach ( $this->coverage->list_by_zone_ids( array_keys( $rows ) ) as $id => $all ) {
			$groups[ $id ] = array_values( array_filter( $all, static fn ( CoverageGroup $group ): bool => $group->isUsable() ) );

			foreach ( $groups[ $id ] as $group ) {
				$places = [ ...$places, $group->root_location_id, ...array_column( $group->members, 'location_id' ) ];
			}
		}

		foreach ( $this->location_repository->find_by_ids( $places ) as $location ) {
			if ( $location->isActive() ) {
				$this->locations[ $location->id ] = $location;
			}
		}

		$this->areas = [];

		foreach ( $rows as $id => $row ) {
			$area = $this->area( $id, $row, $groups[ $id ] ?? [] );

			if ( null !== $area ) {
				$this->areas[ $id ] = $area;
			}
		}

		return $this->areas;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<CoverageGroup>  $groups
	 *
	 * @return array{priority: int, fallback: bool, groups: list<CoverageGroup>, countries: list<string>, only_country: bool, any_country: bool}|null
	 */
	private function area( int $id, array $row, array $groups ): ?array {
		$area = [
			'priority'     => (int) ( $row['priority'] ?? 100 ),
			'fallback'     => false,
			'groups'       => $groups,
			'countries'    => [],
			'only_country' => false,
			'any_country'  => false,
		];

		if ( [] !== $groups ) {
			foreach ( $groups as $group ) {
				if ( isset( $this->locations[ $group->root_location_id ] ) ) {
					$area['countries'][] = $this->locations[ $group->root_location_id ]->country_code;
				}
			}

			return $area;
		}

		// Older areas describe their place with rules, and an address has to match all of them.
		$rules = $this->rules->listByZoneId( $id );

		if ( [] === $rules ) {
			$area['fallback'] = ! empty( $row['is_fallback'] );

			return $area['fallback'] ? $area : null;
		}

		$area['only_country'] = true;

		foreach ( $rules as $rule ) {
			$value = strtoupper( trim( (string) ( $rule['rule_value'] ?? '' ) ) );

			if ( DestinationRuleType::Country->value !== (string) ( $rule['rule_type'] ?? '' ) ) {
				$area['only_country'] = $area['only_country'] && '' === $value;
			} elseif ( '' !== $value ) {
				$area['countries'][] = $value;
			}
		}

		$area['any_country'] = [] === $area['countries'];

		return $area;
	}
}
