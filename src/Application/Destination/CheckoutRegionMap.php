<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Destination;

use CetechDeliveryEngine\Application\Geography\CanonicalLocationResolver;
use CetechDeliveryEngine\Application\Geography\GeographyPackService;
use CetechDeliveryEngine\Domain\CustomerContext\LocationNormalizer;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\CustomerContext\WooCommerceRegions;
use CetechDeliveryEngine\Domain\Geography\GeographyNameNormalizer;

/**
 * Reads a checkout whose region field another plugin has filled with its own entries, such as cities.
 *
 * Each entry stands for a real region and, for a city, a town. Staff see and correct the list under
 * Location Packs. An entry that nobody has matched is read as a town with an unknown region: it can
 * confirm the place the customer chose, never replace it. A shop with WooCommerce's own regions has
 * no such entries, and everything here leaves its addresses as they are.
 */
final class CheckoutRegionMap {

	public const OPTION = 'cetech_de_checkout_region_map';

	private const KEYS_TRANSIENT = 'cetech_de_checkout_region_keys';

	/** @var array<string, array<string, array{label: string, region: string, town: string, source: string}>> */
	private array $entries = [];

	/** @var array<string, array<string, string>> */
	private array $keys = [];

	/** @param (\Closure(string, string, bool): list<string>)|null $town_regions Country, normalized town, and whether a longer name that holds it counts => normalized names of the regions that have it. */
	public function __construct( private ?CanonicalLocationResolver $places = null, private ?\Closure $town_regions = null ) {
	}

	/** @return list<string> Countries of this shop whose region field holds another plugin's entries. */
	public function countries(): array {
		$wc      = function_exists( 'WC' ) ? WC() : null;
		$allowed = is_object( $wc ) && isset( $wc->countries ) && is_object( $wc->countries ) && method_exists( $wc->countries, 'get_shipping_countries' )
			? $wc->countries->get_shipping_countries()
			: [];

		return array_values( array_filter( array_map( 'strval', array_keys( is_array( $allowed ) ? $allowed : [] ) ), fn ( string $country ): bool => [] !== WooCommerceRegions::substitutes( $country ) ) );
	}

	/**
	 * @return array<string, array{label: string, region: string, town: string, source: string}> By code.
	 *         `source` is 'staff', 'suggested', or '' when the region is still unknown.
	 */
	public function entries( string $country ): array {
		$country = LocationNormalizer::country( $country );
		$locale  = function_exists( 'determine_locale' ) ? (string) determine_locale() : '';
		$memo    = $country . '|' . $locale;
		if ( isset( $this->entries[ $memo ] ) ) {
			return $this->entries[ $memo ];
		}

		$entries = [];
		$codes   = WooCommerceRegions::substitutes( $country );
		if ( [] !== $codes ) {
			$saved   = function_exists( 'get_option' ) ? get_option( self::OPTION, [] ) : [];
			$saved   = is_array( $saved ) && is_array( $saved[ $country ] ?? null ) ? $saved[ $country ] : [];
			$regions = WooCommerceRegions::native( $country );
			foreach ( $codes as $code => $label ) {
				$label = LocationNormalizer::collapse_whitespace( html_entity_decode( (string) $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$row   = $saved[ $code ] ?? null;
				if ( is_array( $row ) && isset( $regions[ (string) ( $row['region'] ?? '' ) ] ) ) {
					$entry = [ 'region' => (string) $row['region'], 'town' => LocationNormalizer::collapse_whitespace( (string) ( $row['town'] ?? '' ) ), 'source' => 'staff' ];
				} else {
					$entry = $this->suggest( $country, $label, $regions );
				}
				$entries[ (string) $code ] = [ 'label' => $label ] + $entry;
			}
		}

		return $this->entries[ $memo ] = $entries;
	}

	/**
	 * The same address with the real region and town. Other addresses come back unchanged.
	 *
	 * @param array<string, mixed> $address
	 *
	 * @return array<string, mixed>
	 */
	public function translate( array $address ): array {
		$entries = $this->entries( (string) ( $address['country'] ?? '' ) );
		if ( [] === $entries ) {
			return $address;
		}

		$state = strtoupper( trim( (string) ( $address['state'] ?? '' ) ) );
		$found = null;
		foreach ( $entries as $code => $entry ) {
			if ( strtoupper( (string) $code ) === $state ) {
				$found = $entry;
				break;
			}
		}
		// Such plugins may save only the city's name in the order and leave the region empty.
		if ( null === $found && '' === $state ) {
			$found = $this->entry_named( $entries, (string) ( $address['city'] ?? '' ) );
		}
		if ( null === $found ) {
			return $address;
		}

		$address['state'] = $found['region'];
		if ( array_key_exists( 'state_label', $address ) ) {
			$address['state_label'] = $found['region'];
		}
		// The form hides the town field then, so what it still holds may belong to an earlier choice.
		if ( '' !== $found['town'] ) {
			$address['city'] = $found['town'];
		}

		return $address;
	}

	/** The entry the checkout offers for this place: the region field's own code, or '' when it offers none. */
	public function code_for( MatchingLocation $place ): string {
		$region_only = '';
		$entries     = $this->entries( $place->country_identity );
		$place_key   = [] === $entries ? '' : $this->key_of( $place );
		foreach ( $entries as $code => $entry ) {
			if ( $entry['region'] !== $place->state_identity || '' === $entry['region'] ) {
				continue;
			}
			if ( '' === $entry['town'] ) {
				$region_only = (string) $code;
			} elseif ( '' !== $place->city && $this->same_town( $place, $place_key, (string) $code, $entry ) ) {
				return (string) $code;
			}
		}

		return $region_only;
	}

	/**
	 * The checkout can only offer the towns on its list. When the customer chose a smaller place that is
	 * not on it, the nearest town they can pick in the same region is no contradiction: the delivery
	 * goes to the place they chose. A town that is on the list must be picked itself, whatever name
	 * the list gives it.
	 */
	public function settle( MatchingLocation $chosen, MatchingLocation $address ): MatchingLocation {
		if ( '' === $chosen->city || '' === $chosen->state_identity || $chosen->country_identity !== $address->country_identity || $chosen->state_identity !== $address->state_identity ) {
			return $address;
		}
		$entries = $this->entries( $chosen->country_identity );
		$picked  = [] === $entries ? null : $this->entry_named( $entries, $address->city, $address->state_identity );
		if ( null === $picked ) {
			return $address;
		}
		$own = $this->code_for( $chosen );
		if ( '' !== $own && '' !== $entries[ $own ]['town'] && $entries[ $own ] !== $picked ) {
			return $address;
		}

		return MatchingLocation::fromInput( [ 'city' => $chosen->city, 'canonical_location_key' => $chosen->canonical_location_key ] + $address->toArray() );
	}

	/**
	 * The region of a typed town that certainly doesn't lie in the region of the address, such as
	 * Kumasi with Greater Accra. '' when there is any doubt: a name the town list doesn't know, one
	 * that the region of the address has too, a smaller name that several other regions share, or one
	 * that is part of a place's name there: people say Ningo for Old Ningo, and Labadi.
	 */
	public function town_elsewhere( MatchingLocation $address ): string {
		$regions = WooCommerceRegions::native( $address->country_identity );
		$own     = GeographyNameNormalizer::administrative_core( $this->plain( $regions[ $address->state_identity ] ?? '' ) );
		$town    = GeographyNameNormalizer::normalize( $address->city );
		if ( '' === $own || '' === $town || null === $this->town_regions ) {
			return '';
		}
		$with   = fn ( bool $within ): array => array_map( [ GeographyNameNormalizer::class, 'administrative_core' ], ( $this->town_regions )( $address->country_identity, $town, $within ) );
		$listed = $with( false );
		if ( [] === $listed || in_array( $own, $listed, true ) ) {
			return '';
		}

		$codes = [];
		foreach ( KnownTowns::regions( $address->country_identity ) as $code => $towns ) {
			if ( in_array( $town, array_map( [ GeographyNameNormalizer::class, 'normalize' ], $towns ), true ) ) {
				$codes[] = $code;
			}
		}
		if ( [] === $codes && 1 === count( $listed ) && ! in_array( $own, $with( true ), true ) ) {
			foreach ( $regions as $code => $name ) {
				if ( GeographyNameNormalizer::administrative_core( $this->plain( $name ) ) === $listed[0] ) {
					$codes[] = (string) $code;
				}
			}
		}
		if ( 1 !== count( $codes ) || KnownTowns::once_one_region( $address->country_identity, $codes[0], $address->state_identity ) ) {
			return '';
		}

		return $this->plain( $regions[ $codes[0] ] ?? '' );
	}

	public function region_name( MatchingLocation $address ): string {
		return $this->plain( WooCommerceRegions::native( $address->country_identity )[ $address->state_identity ] ?? '' );
	}

	private function plain( string $label ): string {
		return LocationNormalizer::collapse_whitespace( html_entity_decode( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * @param array<string, array{region: string, town: string}> $rows By code. An empty region removes staff's choice.
	 */
	public function save( string $country, array $rows ): void {
		$country = LocationNormalizer::country( $country );
		$codes   = WooCommerceRegions::substitutes( $country );
		$regions = WooCommerceRegions::native( $country );
		$saved   = get_option( self::OPTION, [] );
		$saved   = is_array( $saved ) ? $saved : [];
		$kept    = is_array( $saved[ $country ] ?? null ) ? $saved[ $country ] : [];
		foreach ( $rows as $code => $row ) {
			if ( ! isset( $codes[ $code ] ) ) {
				continue;
			}
			if ( isset( $regions[ $row['region'] ] ) ) {
				$kept[ $code ] = [ 'region' => $row['region'], 'town' => LocationNormalizer::collapse_whitespace( $row['town'] ) ];
			} else {
				unset( $kept[ $code ] );
			}
		}
		$saved[ $country ] = $kept;
		update_option( self::OPTION, $saved, false );
		$this->entries = [];
		$this->keys    = [];
	}

	/**
	 * Only what is certain: the name of a region, or a town from the checked list. Names in a town
	 * list are no proof, because a hamlet elsewhere can carry a city's name.
	 *
	 * @param array<string, string> $regions
	 *
	 * @return array{region: string, town: string, source: string}
	 */
	private function suggest( string $country, string $label, array $regions ): array {
		$name = GeographyNameNormalizer::normalize( $label );
		foreach ( $regions as $code => $region ) {
			$region = GeographyNameNormalizer::normalize( (string) $region );
			if ( '' !== $name && ( $name === $region || $name === $region . ' region' ) ) {
				return [ 'region' => (string) $code, 'town' => '', 'source' => 'suggested' ];
			}
		}
		foreach ( KnownTowns::regions( $country ) as $code => $towns ) {
			foreach ( $towns as $town ) {
				if ( isset( $regions[ $code ] ) && GeographyNameNormalizer::normalize( $town ) === $name ) {
					return [ 'region' => $code, 'town' => $label, 'source' => 'suggested' ];
				}
			}
		}

		return [ 'region' => '', 'town' => $label, 'source' => '' ];
	}

	/**
	 * @param array<string, array{label: string, region: string, town: string, source: string}> $entries
	 *
	 * @return array{label: string, region: string, town: string, source: string}|null
	 */
	private function entry_named( array $entries, string $name, string $region = '' ): ?array {
		$name = GeographyNameNormalizer::normalize( $name );
		foreach ( $entries as $entry ) {
			if ( '' !== $name && ( '' === $region || $region === $entry['region'] )
				&& ( $name === GeographyNameNormalizer::normalize( $entry['town'] ) || $name === GeographyNameNormalizer::normalize( $entry['label'] ) ) ) {
				return $entry;
			}
		}

		return null;
	}

	/** @param array{label: string, region: string, town: string, source: string} $entry */
	private function same_town( MatchingLocation $place, string $place_key, string $code, array $entry ): bool {
		if ( GeographyNameNormalizer::normalize( $place->city ) === GeographyNameNormalizer::normalize( $entry['town'] ) ) {
			return true;
		}

		// The town list may use another name for the same town ("Madina" is "Medina Estates" there).
		return '' !== $place_key && $place_key === ( $this->location_keys( $place->country_identity )[ $code ] ?? '' );
	}

	/** A town that was typed in full, not picked from the suggestions, has no key yet. */
	private function key_of( MatchingLocation $place ): string {
		if ( '' !== $place->canonical_location_key || '' === $place->city || '' === $place->state_identity || null === $this->places ) {
			return $place->canonical_location_key;
		}

		return $this->locality_key( $place->country_identity, $place->state_identity, $place->city );
	}

	private function locality_key( string $country, string $region, string $town ): string {
		$name     = (string) ( WooCommerceRegions::native( $country )[ $region ] ?? '' );
		$location = $this->places?->resolve( $country, $region, $name, $town, '' )->location;

		return null !== $location && $location->isLocality() ? $location->location_key : '';
	}

	/** @return array<string, string> Code => key of the place in the town list. */
	private function location_keys( string $country ): array {
		if ( null === $this->places ) {
			return [];
		}
		if ( isset( $this->keys[ $country ] ) ) {
			return $this->keys[ $country ];
		}

		$entries = $this->entries( $country );
		$mark    = md5( (string) wp_json_encode( [ $entries, get_option( GeographyPackService::REVISION_OPTION, '' ) ] ) );
		$cached  = get_transient( self::KEYS_TRANSIENT );
		$cached  = is_array( $cached ) ? $cached : [];
		if ( $mark === ( $cached[ $country ]['mark'] ?? '' ) && is_array( $cached[ $country ]['keys'] ?? null ) ) {
			return $this->keys[ $country ] = $cached[ $country ]['keys'];
		}

		$keys = [];
		foreach ( $entries as $code => $entry ) {
			if ( '' === $entry['region'] || '' === $entry['town'] ) {
				continue;
			}
			$key = $this->locality_key( $country, $entry['region'], $entry['town'] );
			if ( '' !== $key ) {
				$keys[ (string) $code ] = $key;
			}
		}
		$cached[ $country ] = [ 'mark' => $mark, 'keys' => $keys ];
		set_transient( self::KEYS_TRANSIENT, $cached, defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 );

		return $this->keys[ $country ] = $keys;
	}
}
