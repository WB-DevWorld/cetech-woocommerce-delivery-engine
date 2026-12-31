<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\CustomerContext;

/**
 * Customer-owned matching location (Delivery Area / rate destination).
 *
 * Identity fields: country, state, city, area, postcode. No street or recipient. The area is a
 * neighbourhood inside the town ("Osu" in Accra), in the customer's own words; its key is known only
 * when the area is in the town list. Places saved before areas existed have none.
 */
final class MatchingLocation {

	public const MAX_AREA_LENGTH = 80;

	private function __construct(
		public readonly string $country,
		public readonly string $state,
		public readonly string $city,
		public readonly string $postcode,
		public readonly string $country_identity,
		public readonly string $state_identity,
		public readonly string $city_identity,
		public readonly string $postcode_identity,
		public readonly string $canonical_location_key = '',
		public readonly string $area = '',
		public readonly string $area_identity = '',
		public readonly string $area_key = ''
	) {
	}

	/**
	 * @param array<string, mixed> $raw
	 */
	public static function fromInput( array $raw ): self {
		$country_raw = (string) ( $raw['country'] ?? '' );
		$state_raw   = (string) ( $raw['state'] ?? '' );
		$city_raw    = (string) ( $raw['city'] ?? '' );
		$postcode    = (string) ( $raw['postcode'] ?? $raw['zip'] ?? '' );
		$canonical   = self::plain_key( $raw['canonical_location_key'] ?? $raw['location_key'] ?? '' );
		$area        = is_scalar( $raw['area'] ?? '' ) ? self::area_text( (string) ( $raw['area'] ?? '' ) ) : '';

		$country = LocationNormalizer::countryDisplay( $country_raw );
		$state   = LocationNormalizer::stateDisplay( $country, $state_raw );

		return new self(
			$country,
			$state,
			LocationNormalizer::cityDisplay( $city_raw ),
			LocationNormalizer::postcode( $postcode ),
			LocationNormalizer::country( $country_raw ),
			LocationNormalizer::state( $country, $state_raw ),
			LocationNormalizer::cityIdentity( $city_raw ),
			LocationNormalizer::postcode( $postcode ),
			$canonical,
			$area,
			LocationNormalizer::cityIdentity( $area ),
			'' === $area ? '' : self::plain_key( $raw['area_key'] ?? '' )
		);
	}

	private static function plain_key( mixed $key ): string {
		return is_scalar( $key ) ? ( preg_replace( '/[^a-zA-Z0-9\-]/', '', trim( (string) $key ) ) ?? '' ) : '';
	}

	/** Customers write areas themselves, so the text is made plain and kept short. */
	private static function area_text( string $area ): string {
		$area = LocationNormalizer::cityDisplay( preg_replace( '/[<>\x00-\x1F\x7F]/u', ' ', $area ) ?? '' );

		return trim( function_exists( 'mb_substr' ) ? mb_substr( $area, 0, self::MAX_AREA_LENGTH ) : substr( $area, 0, self::MAX_AREA_LENGTH ) );
	}

	/** The same place with another area. */
	public function withArea( string $area, string $area_key = '' ): self {
		return self::fromInput( [ 'area' => $area, 'area_key' => $area_key ] + $this->toArray() );
	}

	/** The fields a session, a cookie-free store or a request carries, and nothing derived. */
	public function toInput(): array {
		return array_intersect_key( $this->toArray(), array_flip( [ 'country', 'state', 'city', 'postcode', 'canonical_location_key', 'area', 'area_key' ] ) );
	}

	public function isPresent(): bool {
		return '' !== $this->country_identity;
	}

	public function identity(): string {
		return LocationIdentity::matching(
			$this->country_identity,
			$this->state_identity,
			$this->city_identity,
			$this->postcode_identity,
			$this->canonical_location_key,
			$this->area_identity
		);
	}

	/**
	 * Whether both describe the same country, region, town and postcode.
	 *
	 * The location key is stored only when the customer picks a suggestion, so a town typed in full
	 * has none. A missing key is not a different place; two different keys are, because they tell
	 * apart towns that share a name. In the same way a place without an area is not a different
	 * place, but two different areas of one town are.
	 */
	public function isSamePlaceAs( self $other ): bool {
		return $this->isPresent()
			&& $this->identity_without_key() === $other->identity_without_key()
			&& ( '' === $this->canonical_location_key
				|| '' === $other->canonical_location_key
				|| $this->canonical_location_key === $other->canonical_location_key )
			&& ( '' === $this->area_identity
				|| '' === $other->area_identity
				|| $this->area_identity === $other->area_identity );
	}

	/**
	 * This chosen place with the details of an address inside it, or null when the address is
	 * somewhere else. "Ghana" with an address in Accra gives Accra; "Accra" with one in Kumasi
	 * gives null. A field that is empty on one side is no contradiction.
	 */
	public function narrowedTo( self $address ): ?self {
		if ( ! $this->isPresent() ) {
			return $address->isPresent() ? $address : null;
		}
		if ( $this->country_identity !== $address->country_identity ) {
			return null;
		}

		$keys_known = '' !== $this->canonical_location_key && '' !== $address->canonical_location_key;
		$same_key   = $keys_known && $this->canonical_location_key === $address->canonical_location_key;
		$by_area    = $this->is_called( $address->city_identity );
		$differ     = static fn ( string $chosen, string $typed ): bool => '' !== $chosen && '' !== $typed && $chosen !== $typed;

		if ( $differ( $this->postcode_identity, $address->postcode_identity ) || $differ( $this->area_identity, $address->area_identity ) ) {
			return null;
		}
		if ( ! $same_key ) {
			if ( $differ( $this->state_identity, $address->state_identity ) || ( ! $by_area && $differ( $this->city_identity, $address->city_identity ) ) ) {
				return null;
			}
			// Two towns can share a name; their keys tell them apart.
			if ( ! $by_area && $keys_known && '' !== $this->city_identity && '' !== $address->city_identity ) {
				return null;
			}
		}

		return self::fromInput(
			[
				'country'                => $this->country,
				'state'                  => '' !== $this->state ? $this->state : $address->state,
				'city'                   => '' !== $this->city ? $this->city : $address->city,
				'postcode'               => '' !== $this->postcode ? $this->postcode : $address->postcode,
				'canonical_location_key' => '' !== $this->canonical_location_key && ( '' !== $this->city || '' === $address->city )
					? $this->canonical_location_key
					: $address->canonical_location_key,
				'area'                   => '' !== $this->area ? $this->area : $address->area,
				'area_key'               => '' !== $this->area ? $this->area_key : $address->area_key,
			]
		);
	}

	/** Many people give their area as the town: "Osu" or "Osu, Accra" is this place when Osu in Accra was chosen. */
	private function is_called( string $town ): bool {
		if ( '' === $this->area_identity ) {
			return false;
		}
		$plain = static fn ( string $name ): string => ' ' . trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $name ) ) . ' ';
		$area  = $plain( $this->area_identity );

		return in_array( $plain( $town ), [ $area, $plain( $area . $this->city_identity ), $plain( $this->city_identity . $area ) ], true );
	}

	/**
	 * @param list<self> $locations
	 */
	public static function countDistinctPlaces( array $locations ): int {
		$keys  = [];
		$areas = [];
		foreach ( $locations as $location ) {
			$place          = $location->identity_without_key();
			$keys[ $place ] = $keys[ $place ] ?? [];
			if ( '' !== $location->area_identity ) {
				$areas[ $place ][ $location->area_identity ] = true;
			}
			if ( '' !== $location->canonical_location_key ) {
				$keys[ $place ][ $location->canonical_location_key ] = true;
			}
		}

		$count = 0;
		foreach ( $keys as $place => $known ) {
			$count += max( 1, count( $known ), count( $areas[ $place ] ?? [] ) );
		}

		return $count;
	}

	private function identity_without_key(): string {
		return LocationIdentity::matching(
			$this->country_identity,
			$this->state_identity,
			$this->city_identity,
			$this->postcode_identity
		);
	}

	/**
	 * Matching-level geography for DestinationZoneMatcher (no street).
	 *
	 * @return array<string, string>
	 */
	public function toDestinationArray(): array {
		return [
			'country'                 => $this->country_identity,
			'state'                   => $this->state_identity,
			'city'                    => $this->city,
			'postcode'                => $this->postcode,
			'canonical_location_key'  => $this->canonical_location_key,
		] + $this->areaFields();
	}

	/** Left out when there is no area, so the package of an older line stays what it was. */
	private function areaFields(): array {
		return '' === $this->area ? [] : array_filter( [ 'area' => $this->area, 'area_key' => $this->area_key ], static fn ( string $value ): bool => '' !== $value );
	}

	/**
	 * WooCommerce package destination. Street is optional and never used for area matching.
	 *
	 * @return array<string, string>
	 */
	public function toWcPackageDestination( string $address = '', string $address_2 = '' ): array {
		return [
			'country'                => $this->country_identity,
			'state'                  => $this->state_identity,
			'city'                   => $this->city,
			'postcode'               => $this->postcode,
			'address'                => $address,
			'address_2'              => $address_2,
			'canonical_location_key' => $this->canonical_location_key,
		] + $this->areaFields();
	}

	/**
	 * The most specific place the customer chose, in words: the town, else the region's name, else
	 * the country's name. A region-wide Delivery Area prices a destination that has no town, and
	 * every customer surface (product page, cart, checkout, shipping label, order, emails) prints
	 * this text, so it must never be a bare code such as "GH" while a name is available. The
	 * country code is only the last resort, when WooCommerce cannot name the country.
	 */
	public function publicLocalityLabel(): string {
		$city = trim( $this->city );
		if ( '' !== $city ) {
			return '' === $this->area || $this->area_identity === $this->city_identity ? $city : $this->area . ', ' . $city;
		}

		$region = LocationNormalizer::stateLabel( $this->country, $this->state );
		if ( '' !== $region ) {
			return $region;
		}

		$country = LocationNormalizer::countryLabel( $this->country );

		return '' !== $country ? $country : $this->country;
	}

	/**
	 * @return array<string, string>
	 */
	public function toArray(): array {
		return [
			'country'                 => $this->country,
			'state'                   => $this->state,
			'city'                    => $this->city,
			'postcode'                => $this->postcode,
			'country_identity'        => $this->country_identity,
			'state_identity'          => $this->state_identity,
			'city_identity'           => $this->city_identity,
			'postcode_identity'       => $this->postcode_identity,
			'canonical_location_key'  => $this->canonical_location_key,
		] + ( '' === $this->area ? [] : [ 'area' => $this->area, 'area_identity' => $this->area_identity, 'area_key' => $this->area_key ] );
	}

	/**
	 * @param array<string, mixed> $raw
	 */
	public static function fromArray( array $raw ): self {
		return self::fromInput( $raw );
	}
}
