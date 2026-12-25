<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support;

/**
 * Writes small place lists in the two file formats the importer reads.
 */
final class CetechPlacesFile {

	/**
	 * @param list<string> $lines
	 */
	public static function write( array $lines ): string {
		$file = tempnam( sys_get_temp_dir(), 'places' );
		if ( false === $file ) {
			throw new \RuntimeException( 'No temporary file.' );
		}
		file_put_contents( $file, implode( "\n", $lines ) . "\n" );

		return $file;
	}

	public static function region( string $code, string $name ): string {
		return self::line( 'GH-' . $code, $name, 'A', 'ADM1', $code, '', '' );
	}

	public static function district( string $region, string $number, string $name ): string {
		return self::line( 'GH-' . $region . '-D' . $number, $name, 'A', 'ADM2', $region, $number, '' );
	}

	public static function town( string $id, string $name, string $region, string $district, string $geonames = '', string $status = 'confirmed', string $aliases = '' ): string {
		return self::line( $id, $name, 'P', 'PPL', $region, $district, $aliases, $geonames, $status );
	}

	public static function geonames( string $id, string $name, string $feature, string $admin1, string $admin2 = '' ): string {
		$class = str_starts_with( $feature, 'ADM' ) ? 'A' : 'P';

		return implode( "\t", array_slice( explode( "\t", self::line( $id, $name, $class, $feature, $admin1, $admin2, '' ) ), 0, 19 ) );
	}

	private static function line( string $id, string $name, string $class, string $feature, string $admin1, string $admin2, string $aliases, string $geonames = '', string $status = '' ): string {
		return implode( "\t", [ $id, $name, $name, $aliases, '5.6', '-0.2', $class, $feature, 'GH', '', $admin1, $admin2, '', '', '0', '', '', '', '2026-12-23', $geonames, $status ] );
	}
}
