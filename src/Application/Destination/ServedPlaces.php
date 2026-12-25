<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Destination;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrder;
use CetechDeliveryEngine\Domain\Coverage\CoverageGroup;
use CetechDeliveryEngine\Domain\Coverage\CoverageGroupRepositoryInterface;
use CetechDeliveryEngine\Domain\Coverage\CoverageMember;
use CetechDeliveryEngine\Domain\Enum\CoverageMembership;
use CetechDeliveryEngine\Domain\Enum\CoverageMode;
use CetechDeliveryEngine\Domain\Enum\DestinationRuleType;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocation;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\ServedPlaceScope;
use CetechDeliveryEngine\Domain\Zone\DestinationRuleRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;

/**
 * Which places the product page should offer: those an active Delivery Area can match.
 *
 * Where a delivery fee can be agreed after the order, a place needs no area, so nothing is left out.
 *
 * It only shortens lists. DestinationZoneMatcher decides every price and order, so whenever the areas
 * can't be turned into a list (an "everywhere else" area, an area without a country, an area with
 * older text rules, no active area, a failed read) the list is left unlimited.
 */
final class ServedPlaces {

	/** @var array{countries: list<string>|null, scopes: array<string, ServedPlaceScope>}|null */
	private ?array $resolved = null;

	public function __construct(
		private DestinationZoneRepositoryInterface $zones,
		private DestinationRuleRepositoryInterface $rules,
		private CoverageGroupRepositoryInterface $groups,
		private CanonicalLocationRepositoryInterface $locations
	) {
	}

	/**
	 * @return list<string>|null ISO-2 codes, or null when the list is not limited.
	 */
	public function countries(): ?array {
		$served = $this->resolve()['countries'];

		return null === $served ? null : array_values( array_unique( [ ...$served, ...FeeAfterOrder::countries() ] ) );
	}

	/**
	 * The countries the product page lists: served, and allowed by the shop's own shipping setting.
	 *
	 * @return list<string>|null ISO-2 codes, or null when the list is not limited.
	 */
	public function offered_countries(): ?array {
		$served = $this->countries();
		$shop   = self::shop_countries();
		if ( [] === $shop ) {
			return $served;
		}
		if ( null === $served ) {
			return $shop;
		}
		$offered = array_values( array_intersect( $served, $shop ) );

		return [] === $offered ? $served : $offered;
	}

	/** The country a new shopper starts with: the only one offered, else the shop's own, else none. */
	public function default_country(): string {
		$offered = $this->offered_countries();
		if ( null !== $offered && 1 === count( $offered ) ) {
			return $offered[0];
		}

		$countries = self::woocommerce_countries();
		$base      = null !== $countries && method_exists( $countries, 'get_base_country' ) ? strtoupper( (string) $countries->get_base_country() ) : '';

		return '' !== $base && ( null === $offered || in_array( $base, $offered, true ) ) ? $base : '';
	}

	/**
	 * @return list<string>
	 */
	private static function shop_countries(): array {
		$countries = self::woocommerce_countries();
		$list      = null !== $countries && method_exists( $countries, 'get_shipping_countries' ) ? $countries->get_shipping_countries() : [];

		return is_array( $list ) ? array_map( static fn ( int|string $code ): string => strtoupper( (string) $code ), array_keys( $list ) ) : [];
	}

	private static function woocommerce_countries(): ?object {
		$wc = function_exists( 'WC' ) ? WC() : null;

		return is_object( $wc ) && isset( $wc->countries ) && is_object( $wc->countries ) ? $wc->countries : null;
	}

	/** The served regions and towns of a country, or null when its lists are not limited. */
	public function scope( string $country_code ): ?ServedPlaceScope {
		$country = strtoupper( trim( $country_code ) );

		return in_array( $country, FeeAfterOrder::countries(), true ) ? null : ( $this->resolve()['scopes'][ $country ] ?? null );
	}

	/**
	 * @return array{countries: list<string>|null, scopes: array<string, ServedPlaceScope>}
	 */
	private function resolve(): array {
		if ( null === $this->resolved ) {
			try {
				$this->resolved = $this->read_areas();
			} catch ( \Throwable ) {
				$this->resolved = self::unlimited();
			}
		}

		return $this->resolved;
	}

	/**
	 * @return array{countries: null, scopes: array{}}
	 */
	private static function unlimited(): array {
		return [ 'countries' => null, 'scopes' => [] ];
	}

	/**
	 * @return array{countries: list<string>|null, scopes: array<string, ServedPlaceScope>}
	 */
	private function read_areas(): array {
		$zones = $this->active_zones();
		if ( [] === $zones ) {
			return self::unlimited();
		}

		$usable = [];
		foreach ( $this->groups->list_by_zone_ids( array_keys( $zones ) ) as $zone_id => $zone_groups ) {
			foreach ( $zone_groups as $group ) {
				if ( $group->isUsable() ) {
					$usable[ (int) $zone_id ][] = $group;
				}
			}
		}

		$places    = $this->load_places( $usable );
		$countries = [];
		$parts     = [];
		$by_text   = [];
		foreach ( $zones as $zone_id => $zone ) {
			if ( ! isset( $usable[ $zone_id ] ) ) {
				$country = $this->country_of_text_rules( $zone_id, $zone );
				if ( null === $country ) {
					continue;
				}
				if ( '' === $country ) {
					return self::unlimited();
				}
				$countries[ $country ] = true;
				$by_text[ $country ]   = true;
				continue;
			}

			foreach ( $usable[ $zone_id ] as $group ) {
				$root = $places[ $group->root_location_id ] ?? null;
				$part = $root instanceof CanonicalLocation ? self::part( $group, $root, $places ) : null;
				if ( null === $part ) {
					continue;
				}
				$countries[ $root->country_code ] = true;
				$parts[ $root->country_code ][]   = $part;
			}
		}

		if ( [] === $countries ) {
			return self::unlimited();
		}

		$scopes = [];
		foreach ( $parts as $country => $country_parts ) {
			if ( ! isset( $by_text[ $country ] ) && ! self::covers_whole_country( $country_parts ) ) {
				$scopes[ $country ] = new ServedPlaceScope( self::merge( $country_parts ) );
			}
		}

		return [ 'countries' => array_map( 'strval', array_keys( $countries ) ), 'scopes' => $scopes ];
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function active_zones(): array {
		$zones = [];
		$after = 0;
		do {
			$page = $this->zones->page_after( $after, 100, [ 'status' => RecordStatus::Active->value ] );
			foreach ( $page as $zone ) {
				$id    = (int) ( $zone['id'] ?? 0 );
				$after = max( $after, $id );
				if ( $id > 0 && RecordStatus::Active->value === (string) ( $zone['status'] ?? '' ) ) {
					$zones[ $id ] = $zone;
				}
			}
		} while ( [] !== $page );

		return $zones;
	}

	/**
	 * An area without usable coverage groups is matched by its text rules, all of which must hold.
	 *
	 * @param array<string, mixed> $zone
	 *
	 * @return string|null The country, '' when any country can match, null when the area matches nothing.
	 */
	private function country_of_text_rules( int $zone_id, array $zone ): ?string {
		$rules = $this->rules->listByZoneId( $zone_id );
		if ( [] === $rules ) {
			return empty( $zone['is_fallback'] ) ? null : '';
		}

		foreach ( $rules as $rule ) {
			$value = strtoupper( trim( (string) ( $rule['rule_value'] ?? '' ) ) );
			if ( DestinationRuleType::Country->value === (string) ( $rule['rule_type'] ?? '' ) && '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * @param array<int, list<CoverageGroup>> $usable
	 *
	 * @return array<int, CanonicalLocation> Active places by id.
	 */
	private function load_places( array $usable ): array {
		$ids = [];
		foreach ( $usable as $zone_groups ) {
			foreach ( $zone_groups as $group ) {
				$ids[ $group->root_location_id ] = true;
				foreach ( $group->members as $member ) {
					$ids[ $member->location_id ] = true;
				}
			}
		}

		$places = [];
		foreach ( [] === $ids ? [] : $this->locations->find_by_ids( array_keys( $ids ) ) as $place ) {
			if ( $place->isActive() ) {
				$places[ $place->id ] = $place;
			}
		}

		return $places;
	}

	/**
	 * @param array<int, CanonicalLocation> $places
	 *
	 * @return array{include: list<CanonicalLocation>, exclude: list<CanonicalLocation>}|null
	 */
	private static function part( CoverageGroup $group, CanonicalLocation $root, array $places ): ?array {
		$pick = static fn ( CoverageMembership $membership ): array => array_values(
			array_filter(
				array_map(
					static fn ( CoverageMember $member ): ?CanonicalLocation => $places[ $member->location_id ] ?? null,
					$group->members_of( $membership )
				)
			)
		);

		$include = CoverageMode::SelectedDescendants === $group->mode ? $pick( CoverageMembership::Include ) : [ $root ];

		return [] === $include ? null : [ 'include' => $include, 'exclude' => $pick( CoverageMembership::Exclude ) ];
	}

	/**
	 * @param list<array{include: list<CanonicalLocation>, exclude: list<CanonicalLocation>}> $parts
	 */
	private static function covers_whole_country( array $parts ): bool {
		foreach ( $parts as $part ) {
			if ( [] !== $part['exclude'] ) {
				continue;
			}
			foreach ( $part['include'] as $place ) {
				if ( $place->isCountry() ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Parts without exceptions become one, so the town search stays one short condition.
	 *
	 * @param list<array{include: list<CanonicalLocation>, exclude: list<CanonicalLocation>}> $parts
	 *
	 * @return list<array{include: list<CanonicalLocation>, exclude: list<CanonicalLocation>}>
	 */
	private static function merge( array $parts ): array {
		$plain  = [];
		$merged = [];
		foreach ( $parts as $part ) {
			if ( [] !== $part['exclude'] ) {
				$merged[] = $part;
				continue;
			}
			foreach ( $part['include'] as $place ) {
				$plain[ $place->id ] = $place;
			}
		}
		if ( [] !== $plain ) {
			$merged[] = [ 'include' => array_values( $plain ), 'exclude' => [] ];
		}

		return $merged;
	}
}
