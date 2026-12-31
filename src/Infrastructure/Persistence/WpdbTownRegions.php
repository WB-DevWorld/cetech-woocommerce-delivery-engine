<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

/** The regions in which the town list knows a place of this name. */
final class WpdbTownRegions {

	/** @var array<string, list<string>> */
	private array $answers = [];

	/** @return list<string> Normalized names of regions. Empty when the name is unknown or the list can't be read. */
	public function of( string $country, string $normalized_town, bool $within = false ): array {
		return $this->answers[ $country . '|' . $normalized_town . '|' . (int) $within ] ??= $this->read( $country, $normalized_town, $within );
	}

	/**
	 * @param bool $within Places whose longer name holds the town as words, such as Old Ningo for Ningo.
	 * @return list<string>
	 */
	private function read( string $country, string $town, bool $within ): array {
		global $wpdb;
		if ( '' === $town ) {
			return [];
		}
		$places  = TableNames::for( GeographySchema::LOCATIONS_SUFFIX );
		$aliases = TableNames::for( GeographySchema::ALIASES_SUFFIX );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names of this plugin.
		$paths = (array) $wpdb->get_col(
			$within
			? $wpdb->prepare(
				"SELECT ancestry_path FROM `{$places}` WHERE country_code = %s AND CONCAT( ' ', normalized_name, ' ' ) LIKE %s AND status = 'active' AND location_type = 'locality'",
				$country,
				'% ' . $wpdb->esc_like( $town ) . ' %'
			)
			: $wpdb->prepare(
				"SELECT ancestry_path FROM `{$places}` WHERE country_code = %s AND normalized_name = %s AND status = 'active' AND location_type = 'locality'
				UNION SELECT p.ancestry_path FROM `{$aliases}` a JOIN `{$places}` p ON p.id = a.location_id
				WHERE a.normalized_alias = %s AND a.status = 'active' AND p.country_code = %s AND p.status = 'active' AND p.location_type = 'locality'",
				$country,
				$town,
				$town,
				$country
			)
		);
		$above = [];
		foreach ( $paths as $path ) {
			foreach ( explode( '/', (string) $path ) as $id ) {
				if ( (int) $id > 0 ) {
					$above[ (int) $id ] = true;
				}
			}
		}
		if ( [] === $above ) {
			return [];
		}
		$ids = implode( ',', array_keys( $above ) );

		return array_values( array_unique( array_map( 'strval', (array) $wpdb->get_col( "SELECT normalized_name FROM `{$places}` WHERE id IN ({$ids}) AND administrative_level = 1" ) ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
