<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Destination;

/**
 * Larger towns whose region is beyond doubt, for matching a list of cities to regions.
 *
 * A name that two regions share ("Akropong", "Mampong", "Tafo") is left out on purpose: staff choose.
 */
final class KnownTowns {

	private const GHANA = [
		'AA' => [ 'Accra', 'Adenta', 'Adenta East', 'Ashaiman', 'Dome', 'Gbawe', 'Lashibi', 'Madina', 'Nungua', 'Taifa', 'Tema', 'Tema New Town', 'Teshie' ],
		'AF' => [ 'Bechem', 'Duayaw Nkwanta', 'Goaso' ],
		'AH' => [ 'Agogo', 'Bekwai', 'Ejura', 'Konongo', 'Kumasi', 'Obuasi' ],
		'BE' => [ 'Atebubu', 'Kintampo', 'Nkoranza', 'Techiman' ],
		'BO' => [ 'Banda Ahenkro', 'Berekum', 'Dormaa Ahenkro', 'Drobo', 'Sunyani', 'Wenchi' ],
		'CP' => [ 'Agona Swedru', 'Anomabu', 'Apam', 'Assin Foso', 'Cape Coast', 'Dunkwa-on-Offin', 'Elmina', 'Foso', 'Kasoa', 'Mumford', 'Nyakrom', 'Oduponkpehe', 'Saltpond', 'Winneba' ],
		'EP' => [ 'Aburi', 'Akim Oda', 'Akim Swedru', 'Akwatia', 'Asamankese', 'Begoro', 'Kade', 'Kibi', 'Koforidua', 'Mpraeso', 'Nkawkaw', 'Nsawam', 'Somanya', 'Suhum' ],
		'NE' => [ 'Nalerigu', 'Walewale' ],
		'NP' => [ 'Kpandae', 'Kpandai', 'Nyankpala', 'Savelugu', 'Tamale', 'Yendi' ],
		'OT' => [ 'Dambai', 'Kete-Krachi' ],
		'SV' => [ 'Bole', 'Damongo', 'Salaga' ],
		'TV' => [ 'Aflao', 'Anloga', 'Ho', 'Hohoe', 'Keta', 'Kpando', 'Kpandu' ],
		'UE' => [ 'Bawku', 'Bolgatanga', 'Navrongo' ],
		'UW' => [ 'Wa' ],
		'WN' => [ 'Bibiani', 'Sefwi Wiawso' ],
		'WP' => [ 'Aboso', 'Axim', 'Effiakuma', 'Prestea', 'Sekondi', 'Sekondi-Takoradi', 'Shama', 'Takoradi', 'Tarkwa' ],
	];

	/** Regions that were one until 2019. People still write the old name, and WooCommerce still offers Brong-Ahafo. */
	private const GHANA_ONCE_ONE = [ [ 'BA', 'AF', 'BO', 'BE' ], [ 'NP', 'NE', 'SV' ], [ 'TV', 'OT' ], [ 'WP', 'WN' ] ];

	public static function once_one_region( string $country, string $one, string $other ): bool {
		foreach ( 'GH' === $country ? self::GHANA_ONCE_ONE : [] as $family ) {
			if ( in_array( $one, $family, true ) && in_array( $other, $family, true ) ) {
				return true;
			}
		}

		return false;
	}

	/** @return list<string> Codes of regions that no longer exist and whose successors have codes of their own. */
	public static function former_regions( string $country ): array {
		return 'GH' === strtoupper( $country ) ? [ 'BA' ] : [];
	}

	/** @return array<string, list<string>> WooCommerce's code of a region => towns in it. */
	public static function regions( string $country ): array {
		return 'GH' === $country ? self::GHANA : [];
	}
}
