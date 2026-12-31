<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

use CetechDeliveryEngine\Application\Geography\CanonicalLocationResolver;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\CustomerContext\WooCommerceRegions;

/**
 * The rules the product page already applies to a shopper's location, for the embeds.
 *
 * Matching-level geography only (country, region, city, postcode, canonical key), never a street.
 * In a country with a usable location pack, a typed city without a valid canonical key is not kept:
 * the same rule as CustomerBrowsingLocationStore and MatchingLocationOptionsEndpoint.
 */
final class EmbedLocationPolicy {

	/** Longest country, region or city the shopping destination keeps. */
	public const MAX_FIELD_LENGTH = 100;

	public const MAX_POSTCODE_LENGTH = 20;

	/** A canonical place key (region or city): letters, digits and hyphens. */
	public const KEY_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9-]{0,63}\z/';

	public function __construct(
		private ?CanonicalLocationResolver $resolver = null
	) {
	}

	/**
	 * Validation before a shopping destination reaches the session or user meta: every field within
	 * its length cap, the country one WooCommerce allows, the region one WooCommerce lists for that
	 * country (when it lists any), the postcode plain, and a well-formed place key (else the key is
	 * dropped). Returns null when the destination must not be stored.
	 */
	public function validate_destination( MatchingLocation $location ): ?MatchingLocation {
		if ( ! $location->isPresent() ) {
			return null;
		}

		foreach ( [ $location->country, $location->state, $location->city ] as $field ) {
			if ( self::length( $field ) > self::MAX_FIELD_LENGTH ) {
				return null;
			}
		}
		if ( strlen( $location->postcode ) > self::MAX_POSTCODE_LENGTH || 1 !== preg_match( '/\A[A-Za-z0-9 -]*\z/', $location->postcode ) ) {
			return null;
		}

		$countries = self::woocommerce_countries();
		if ( null === $countries || ! method_exists( $countries, 'get_allowed_countries' ) ) {
			return null;
		}
		$allowed = $countries->get_allowed_countries();
		if ( ! is_array( $allowed ) || ! array_key_exists( $location->country_identity, $allowed ) ) {
			return null;
		}

		if ( '' !== $location->state ) {
			$states = WooCommerceRegions::native( $location->country_identity );
			if ( [] !== $states && ! self::state_is_listed( $location->state, $states ) ) {
				return null;
			}
		}

		$key = $location->canonical_location_key;
		if ( '' === $key || 1 === preg_match( self::KEY_PATTERN, $key ) ) {
			return $location;
		}

		return MatchingLocation::fromInput(
			[
				'country'                => $location->country,
				'state'                  => $location->state,
				'city'                   => $location->city,
				'postcode'               => $location->postcode,
				'canonical_location_key' => '',
			]
		);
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

	/**
	 * @param array<mixed> $states WooCommerce code => name.
	 */
	private static function state_is_listed( string $state, array $states ): bool {
		$wanted = strtolower( trim( $state ) );
		foreach ( $states as $code => $name ) {
			if ( strtolower( (string) $code ) === $wanted || ( is_string( $name ) && strtolower( trim( $name ) ) === $wanted ) ) {
				return true;
			}
		}

		return false;
	}

	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	private static function woocommerce_countries(): ?object {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}

		$wc = WC();

		return is_object( $wc ) && isset( $wc->countries ) && is_object( $wc->countries ) ? $wc->countries : null;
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
