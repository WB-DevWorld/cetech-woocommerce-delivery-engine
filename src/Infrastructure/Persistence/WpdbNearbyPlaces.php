<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Domain\Geography\CanonicalLocation;
use CetechDeliveryEngine\Domain\Geography\GeographyDistance;
use CetechDeliveryEngine\Domain\Geography\GeographyNameNormalizer;

/**
 * Places around a town, nearest first, to suggest as its areas. The town list holds towns and
 * neighbourhoods side by side ("Osu" beside "Accra"), so nearness is what ties them together.
 */
final class WpdbNearbyPlaces {

	/** Without a typed name only what lies close by is worth showing. */
	private const NEARBY_KM = 15.0;

	/** @return list<CanonicalLocation> */
	public function around( CanonicalLocation $town, string $typed, int $limit = 25 ): array {
		if ( null === $town->latitude || null === $town->longitude ) {
			return [];
		}

		global $wpdb;
		$name  = GeographyNameNormalizer::normalize( $typed );
		$km    = '' === $name ? self::NEARBY_KM : GeographyDistance::AREA_LIMIT_KM;
		$north = $km / 111.2;
		$east  = $north / max( 0.2, cos( deg2rad( $town->latitude ) ) );
		$table = TableNames::for( GeographySchema::LOCATIONS_SUFFIX );
		$sql   = "SELECT * FROM `{$table}` WHERE country_code = %s AND location_type = 'locality' AND status = 'active' AND id <> %d
			AND latitude BETWEEN %f AND %f AND longitude BETWEEN %f AND %f";
		$args  = [ $town->country_code, $town->id, $town->latitude - $north, $town->latitude + $north, $town->longitude - $east, $town->longitude + $east ];
		if ( '' !== $name ) {
			$sql   .= " AND ( normalized_name LIKE %s OR normalized_name LIKE %s )";
			$args[] = $wpdb->esc_like( $name ) . '%';
			$args[] = '% ' . $wpdb->esc_like( $name ) . '%';
		}
		$sql   .= ' ORDER BY POW( latitude - %f, 2 ) + POW( longitude - %f, 2 ) ASC, id ASC LIMIT %d';
		$args[] = $town->latitude;
		$args[] = $town->longitude;
		$args[] = max( 1, min( 50, $limit ) );

		$found = [];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the table name is ours.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A ) as $row ) {
			$place = CanonicalLocation::fromRow( $row );
			// Several list entries can carry the same name; the nearest one is enough.
			$found[ $place->normalized_name ] ??= $place;
		}

		return array_values( $found );
	}
}
