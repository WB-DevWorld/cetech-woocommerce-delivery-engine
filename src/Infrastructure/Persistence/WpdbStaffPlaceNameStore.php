<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Domain\Enum\GeographyLocationType;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocation;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\LocationAliasRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\StaffPlaceNameStoreInterface;

final class WpdbStaffPlaceNameStore implements StaffPlaceNameStoreInterface {

	public function __construct(
		private LocationAliasRepositoryInterface $aliases,
		private CanonicalLocationRepositoryInterface $locations
	) {
	}

	public function staff_names( int $location_id ): array {
		global $wpdb;
		$table = TableNames::for( GeographySchema::ALIASES_SUFFIX );
		$sql   = "SELECT alias FROM `{$table}` WHERE location_id = %d AND alias_type = %s AND status = %s AND generation_token = %s ORDER BY alias ASC";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_col( $wpdb->prepare( $sql, $location_id, self::ALIAS_TYPE, RecordStatus::Active->value, '' ) );

		return is_array( $rows ) ? array_map( 'strval', $rows ) : [];
	}

	public function places_called( int $region_id, string $normalized_name ): array {
		$region = $this->locations->find_by_id( $region_id );
		if ( ! $region instanceof CanonicalLocation || '' === $region->ancestry_path ) {
			return [];
		}

		global $wpdb;
		$locations = TableNames::for( GeographySchema::LOCATIONS_SUFFIX );
		$aliases   = TableNames::for( GeographySchema::ALIASES_SUFFIX );
		$active    = RecordStatus::Active->value;
		$sql       = "SELECT * FROM `{$locations}` loc WHERE loc.country_code = %s AND loc.location_type = %s AND loc.status = %s AND loc.ancestry_path LIKE %s
			AND (loc.normalized_name = %s OR loc.id IN (SELECT als.location_id FROM `{$aliases}` als WHERE als.normalized_alias = %s AND als.status = %s AND als.generation_token = %s))
			ORDER BY loc.id ASC LIMIT 20";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $region->country_code, GeographyLocationType::Locality->value, $active, $wpdb->esc_like( $region->ancestry_path ) . '%', $normalized_name, $normalized_name, $active, '' ), ARRAY_A );

		return array_map( [ CanonicalLocation::class, 'fromRow' ], is_array( $rows ) ? array_values( $rows ) : [] );
	}

	public function add( int $location_id, string $name, string $normalized_name ): void {
		$this->aliases->add_alias( $location_id, $name, $normalized_name, '', self::ALIAS_TYPE );
	}

	public function remove( int $location_id, string $normalized_name ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete(
			TableNames::for( GeographySchema::ALIASES_SUFFIX ),
			[
				'location_id'      => $location_id,
				'normalized_alias' => $normalized_name,
				'alias_type'       => self::ALIAS_TYPE,
				'generation_token' => '',
			]
		);
		if ( false === $deleted ) {
			throw new \RuntimeException( 'Failed to remove a local place name.' );
		}

		return (int) $deleted > 0;
	}
}
