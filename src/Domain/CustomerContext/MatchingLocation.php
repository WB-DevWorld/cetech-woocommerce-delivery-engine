<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\CustomerContext;

/**
 * Customer-owned matching location (Delivery Area / rate destination).
 *
 * Identity fields: country, state, city, postcode. No street or recipient.
 */
final class MatchingLocation {

	private function __construct(
		public readonly string $country,
		public readonly string $state,
		public readonly string $city,
		public readonly string $postcode,
		public readonly string $country_identity,
		public readonly string $state_identity,
		public readonly string $city_identity,
		public readonly string $postcode_identity,
		public readonly string $canonical_location_key = ''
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
		$canonical   = trim( (string) ( $raw['canonical_location_key'] ?? $raw['location_key'] ?? '' ) );
		$canonical   = preg_replace( '/[^a-zA-Z0-9\-]/', '', $canonical ) ?? '';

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
			$canonical
		);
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
			$this->canonical_location_key
		);
	}

	/**
	 * Whether both describe the same country, region, town and postcode.
	 *
	 * The location key is stored only when the customer picks a suggestion, so a town typed in full
	 * has none. A missing key is not a different place; two different keys are, because they tell
	 * apart towns that share a name.
	 */
	public function isSamePlaceAs( self $other ): bool {
		return $this->isPresent()
			&& $this->identity_without_key() === $other->identity_without_key()
			&& ( '' === $this->canonical_location_key
				|| '' === $other->canonical_location_key
				|| $this->canonical_location_key === $other->canonical_location_key );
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
		$differ     = static fn ( string $chosen, string $typed ): bool => '' !== $chosen && '' !== $typed && $chosen !== $typed;

		if ( $differ( $this->postcode_identity, $address->postcode_identity ) ) {
			return null;
		}
		if ( ! $same_key ) {
			if ( $differ( $this->state_identity, $address->state_identity ) || $differ( $this->city_identity, $address->city_identity ) ) {
				return null;
			}
			// Two towns can share a name; their keys tell them apart.
			if ( $keys_known && '' !== $this->city_identity && '' !== $address->city_identity ) {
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
			]
		);
	}

	/**
	 * @param list<self> $locations
	 */
	public static function countDistinctPlaces( array $locations ): int {
		$keys = [];
		foreach ( $locations as $location ) {
			$place          = $location->identity_without_key();
			$keys[ $place ] = $keys[ $place ] ?? [];
			if ( '' !== $location->canonical_location_key ) {
				$keys[ $place ][ $location->canonical_location_key ] = true;
			}
		}

		return array_sum( array_map( static fn ( array $known ): int => max( 1, count( $known ) ), $keys ) );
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
		];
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
		];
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
			return $city;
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
		];
	}

	/**
	 * @param array<string, mixed> $raw
	 */
	public static function fromArray( array $raw ): self {
		return self::fromInput( $raw );
	}
}
