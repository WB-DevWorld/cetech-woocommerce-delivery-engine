<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Geography;

use CetechDeliveryEngine\Domain\Geography\CanonicalLocation;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\GeographyNameNormalizer;
use CetechDeliveryEngine\Domain\Geography\LocationAliasRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\StaffPlaceNameStoreInterface;

/**
 * Lets staff give a place the names people use for it. Shoppers then find the place by
 * that name, and an address typed with it matches the place.
 */
final class LocalPlaceNames {

	public const SEARCH_LIMIT = 20;

	/** The database column holds 191 characters. */
	public const MAX_LENGTH = 100;

	public function __construct(
		private CanonicalLocationRepositoryInterface $locations,
		private LocationAliasRepositoryInterface $aliases,
		private StaffPlaceNameStoreInterface $names,
		private GeographyPackService $packs
	) {
	}

	/**
	 * @return list<array{id:int,name:string,area:string,other_names:list<string>,staff_names:list<string>}>
	 */
	public function search( string $country_code, string $query ): array {
		if ( '' === GeographyNameNormalizer::normalize( $query ) ) {
			return [];
		}
		$rows = [];
		foreach ( $this->locations->search_localities( $country_code, null, $query, self::SEARCH_LIMIT ) as $place ) {
			$staff  = $this->names->staff_names( $place->id );
			$rows[] = [
				'id'          => $place->id,
				'name'        => $place->canonical_name,
				'area'        => $this->locations->display_breadcrumb( $place ),
				'other_names' => array_values( array_diff( $this->aliases->list_for_location( $place->id ), $staff ) ),
				'staff_names' => $staff,
			];
		}

		return $rows;
	}

	/**
	 * @return string A message for staff when the name was not added, or ''.
	 */
	public function add( int $location_id, string $name ): string {
		$place = $this->place( $location_id );
		if ( null === $place ) {
			return __( 'This place no longer exists. Search for it again.', 'cetech-woocommerce-delivery-engine' );
		}
		$name       = trim( preg_replace( '/\s+/u', ' ', $name ) ?? '' );
		$normalized = GeographyNameNormalizer::normalize( $name );
		if ( '' === $normalized || 1 !== preg_match( '/\p{L}/u', $name ) ) {
			return __( 'Enter a name with letters.', 'cetech-woocommerce-delivery-engine' );
		}
		if ( strlen( $name ) > self::MAX_LENGTH || strlen( $normalized ) > self::MAX_LENGTH ) {
			return __( 'This name is too long.', 'cetech-woocommerce-delivery-engine' );
		}

		$region_id = $this->region_id( $place );
		foreach ( $this->names->places_called( $region_id, $normalized ) as $other ) {
			if ( $other->id === $place->id ) {
				return __( 'This place already has that name.', 'cetech-woocommerce-delivery-engine' );
			}

			return sprintf(
				/* translators: 1: place name, 2: district and region */
				__( 'That name already belongs to %1$s (%2$s). Two places in one region with the same name would make typed addresses unclear.', 'cetech-woocommerce-delivery-engine' ),
				$other->canonical_name,
				$this->locations->display_breadcrumb( $other )
			);
		}

		$this->names->add( $place->id, $name, $normalized );
		$this->packs->bump_revision();

		return '';
	}

	public function remove( int $location_id, string $name ): bool {
		$removed = $this->names->remove( $location_id, GeographyNameNormalizer::normalize( $name ) );
		if ( $removed ) {
			$this->packs->bump_revision();
		}

		return $removed;
	}

	private function place( int $location_id ): ?CanonicalLocation {
		$place = $this->locations->find_by_id( $location_id );

		return $place instanceof CanonicalLocation && $place->isActive() && $place->isLocality() ? $place : null;
	}

	private function region_id( CanonicalLocation $place ): int {
		$ids = array_values( array_filter( array_map( 'intval', explode( '/', $place->ancestry_path ) ) ) );

		// Country, region, ... A town directly under the country is compared with the whole country.
		return count( $ids ) > 2 ? $ids[1] : ( $ids[0] ?? 0 );
	}
}
