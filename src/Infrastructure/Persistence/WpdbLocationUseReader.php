<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Domain\Geography\LocationUseReaderInterface;

final class WpdbLocationUseReader implements LocationUseReaderInterface {

	public function used_location_ids(): array {
		global $wpdb;
		$groups  = TableNames::for( CoverageSchema::GROUPS_SUFFIX );
		$members = TableNames::for( CoverageSchema::MEMBERS_SUFFIX );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_col( "SELECT root_location_id FROM `{$groups}` WHERE root_location_id > 0 UNION SELECT location_id FROM `{$members}` WHERE location_id > 0" );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			// An unread list must stop the import: without it, places could leave a Delivery Area.
			throw new \RuntimeException( 'Could not read which places the Delivery Areas use.' );
		}

		return array_values( array_map( 'intval', $rows ) );
	}
}
