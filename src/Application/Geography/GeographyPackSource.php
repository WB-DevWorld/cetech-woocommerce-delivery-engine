<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Geography;

use CetechDeliveryEngine\Domain\Enum\GeographyProvider;

/**
 * Where a location pack comes from: its download address, licence and credit line.
 */
final class GeographyPackSource {

	public const CETECH_URL_PATTERN = 'https://raw.githubusercontent.com/WB-DevWorld/cetech-open-places/main/releases/current/packs/%s.zip';

	/** @var list<string> Countries CETECH's open place list has a pack for. */
	public const CETECH_COUNTRIES = [ 'GH' ];

	private function __construct(
		public readonly GeographyProvider $provider,
		public readonly string $url_pattern,
		public readonly string $license_name,
		public readonly string $license_url,
		public readonly string $attribution
	) {
	}

	public static function for_provider( GeographyProvider $provider ): self {
		return match ( $provider ) {
			GeographyProvider::CetechPlaces => new self(
				$provider,
				self::CETECH_URL_PATTERN,
				'ODbL 1.0',
				'https://opendatacommons.org/licenses/odbl/1-0/',
				'Place list: CETECH open places (https://github.com/WB-DevWorld/cetech-open-places), Open Database License 1.0. Contains data © OpenStreetMap contributors (ODbL 1.0), GeoNames (CC BY 4.0) and dr5hn/countries-states-cities-database (ODbL 1.0).'
			),
			GeographyProvider::GeoNames => new self(
				$provider,
				GeoNamesPackImporter::SOURCE_URL_PATTERN,
				GeoNamesPackImporter::LICENSE_NAME,
				GeoNamesPackImporter::LICENSE_URL,
				GeoNamesPackImporter::ATTRIBUTION
			),
			default => throw new \InvalidArgumentException( 'This provider has no location packs.' ),
		};
	}

	/** The list to offer first: CETECH's own where it has one. */
	public static function recommended( string $country_code ): GeographyProvider {
		return in_array( strtoupper( $country_code ), self::CETECH_COUNTRIES, true ) ? GeographyProvider::CetechPlaces : GeographyProvider::GeoNames;
	}

	public function covers( string $country_code ): bool {
		return GeographyProvider::CetechPlaces !== $this->provider
			|| in_array( strtoupper( $country_code ), self::CETECH_COUNTRIES, true );
	}

	public function url( string $country_code ): string {
		return sprintf( $this->url_pattern, strtoupper( $country_code ) );
	}

	/**
	 * Which list a gazetteer file holds. CETECH's IDs start with a country code (GH-AA-00001);
	 * GeoNames IDs are numbers.
	 */
	public static function detect( string $file_path ): GeographyProvider {
		$handle = is_readable( $file_path ) ? fopen( $file_path, 'rb' ) : false;
		if ( false === $handle ) {
			return GeographyProvider::GeoNames;
		}
		$line = '';
		for ( $i = 0; $i < 50 && '' === $line; $i++ ) {
			$read = fgets( $handle );
			if ( false === $read ) {
				break;
			}
			$read = trim( $read );
			$line = str_starts_with( $read, '#' ) ? '' : $read;
		}
		fclose( $handle );

		return 1 === preg_match( '/^[A-Z]{2}-[A-Z0-9]{1,3}[-\t]/', $line ) ? GeographyProvider::CetechPlaces : GeographyProvider::GeoNames;
	}
}
