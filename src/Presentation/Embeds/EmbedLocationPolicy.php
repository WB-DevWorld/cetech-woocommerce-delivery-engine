<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

use CetechDeliveryEngine\Application\Geography\CanonicalLocationResolver;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;

/**
 * The rules the product page already applies to a shopper's location, for the embeds.
 *
 * Matching-level geography only (country, region, city, postcode, canonical key), never a street.
 * In a country with a usable location pack, a typed city without a valid canonical key is not kept:
 * the same rule as CustomerBrowsingLocationStore and MatchingLocationOptionsEndpoint.
 */
final class EmbedLocationPolicy {

	public function __construct(
		private ?CanonicalLocationResolver $resolver = null
	) {
	}

	/** The location to store, or null when nothing usable remains. */
	public function accept( MatchingLocation $location ): ?MatchingLocation {
		if ( ! $location->isPresent() ) {
			return null;
		}

		if ( $this->city_is_verified_or_irrelevant( $location ) ) {
			return $location;
		}

		return MatchingLocation::fromInput(
			[
				'country'                => $location->country,
				'state'                  => $location->state,
				'city'                   => '',
				'postcode'               => $location->postcode,
				'canonical_location_key' => '',
			]
		);
	}

	/** Same decision as the product page before it remembers a browsing location. */
	public function may_persist_browsing( MatchingLocation $location ): bool {
		return $location->isPresent() && $this->city_is_verified_or_irrelevant( $location );
	}

	/**
	 * @return array{country: string, state: string, city: string, postcode: string, canonical_location_key: string}
	 */
	public static function to_storage( MatchingLocation $location ): array {
		return [
			'country'                => $location->country,
			'state'                  => $location->state,
			'city'                   => $location->city,
			'postcode'               => $location->postcode,
			'canonical_location_key' => $location->canonical_location_key,
		];
	}

	/**
	 * Reads matching fields from a request array under the given names (already unslashed).
	 *
	 * @param array<string, mixed> $request
	 */
	public static function from_request( array $request ): MatchingLocation {
		$read = static fn ( string $name ): string => isset( $request[ $name ] ) && is_scalar( $request[ $name ] ) ? (string) $request[ $name ] : '';

		return MatchingLocation::fromInput(
			[
				'country'                => $read( 'country' ),
				'state'                  => $read( 'state' ),
				'city'                   => $read( 'city' ),
				'postcode'               => $read( 'postcode' ),
				'canonical_location_key' => $read( 'location_key' ),
			]
		);
	}

	private function city_is_verified_or_irrelevant( MatchingLocation $location ): bool {
		if ( ! $this->resolver instanceof CanonicalLocationResolver ) {
			return true;
		}

		$country = $location->country_identity;
		if ( ! $this->resolver->country_has_usable_pack( $country ) || '' === trim( $location->city ) ) {
			return true;
		}

		$key = $location->canonical_location_key;

		return '' !== $key && null !== $this->resolver->require_valid_key( $key, $country );
	}
}
