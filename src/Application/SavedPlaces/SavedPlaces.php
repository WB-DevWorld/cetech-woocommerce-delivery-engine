<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\SavedPlaces;

use CetechDeliveryEngine\Application\Destination\CheckoutRegionMap;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\CustomerContext\WooCommerceRegions;
use CetechDeliveryEngine\Domain\SavedPlace\SavedPlace;

/**
 * The delivery places of one signed-in customer, in their own user profile.
 *
 * Two places never share a name and no address is kept twice, so that a name always means one door.
 * Orders hold their own copy of the address: nothing here changes one.
 */
final class SavedPlaces {

	public const USER_META_KEY = '_cetech_de_saved_places';

	/** The place picked on a product page, until the checkout has filled it in. */
	public const PICKED_SESSION_KEY = 'cetech_de_picked_saved_place';

	public const MOST = 20;

	public function __construct( private ?CheckoutRegionMap $regions = null ) {
	}

	/** @return list<SavedPlace> */
	public function of( int $user_id ): array {
		$stored = $user_id > 0 ? get_user_meta( $user_id, self::USER_META_KEY, true ) : null;
		$places = [];
		foreach ( is_array( $stored ) ? $stored : [] as $row ) {
			if ( is_array( $row ) && is_string( $row['id'] ?? null ) && '' !== $row['id'] ) {
				$places[] = SavedPlace::from_input( $row, $row['id'] );
			}
		}

		return $places;
	}

	public function find( int $user_id, string $id ): ?SavedPlace {
		foreach ( $this->of( $user_id ) as $place ) {
			if ( $place->id === $id ) {
				return $place;
			}
		}

		return null;
	}

	/**
	 * Adds a place, or changes the one with this id.
	 *
	 * @param array<string, mixed> $raw
	 *
	 * @return array{place: ?SavedPlace, errors: array<string, string>} Errors by field, in the customer's language.
	 */
	public function save( int $user_id, array $raw, string $id = '' ): array {
		$places = $this->of( $user_id );
		$known  = '' === $id ? null : $this->find( $user_id, $id );
		if ( $user_id <= 0 || ( '' !== $id && null === $known ) ) {
			return [ 'place' => null, 'errors' => [ 'name' => __( 'This place is no longer in your account. Please add it again.', 'cetech-woocommerce-delivery-engine' ) ] ];
		}

		$place  = SavedPlace::from_input( $this->keep_key( $raw, $known ), $known->id ?? wp_generate_uuid4() );
		$others = array_values( array_filter( $places, static fn ( SavedPlace $other ): bool => $other->id !== $place->id ) );
		$errors = $this->errors( $place, $others );
		if ( [] !== $errors ) {
			return [ 'place' => null, 'errors' => $errors ];
		}

		$kept = [];
		foreach ( $places as $other ) {
			$kept[] = $other->id === $place->id ? $place : ( $place->usual && $other->usual ? $other->with( $other->name, false ) : $other );
		}
		if ( null === $known ) {
			$kept[] = $place;
		}
		$this->write( $user_id, $kept );

		return [ 'place' => $place, 'errors' => [] ];
	}

	public function remove( int $user_id, string $id ): bool {
		$places = $this->of( $user_id );
		$kept   = array_values( array_filter( $places, static fn ( SavedPlace $place ): bool => $place->id !== $id ) );
		if ( count( $kept ) === count( $places ) ) {
			return false;
		}
		$this->write( $user_id, $kept );

		return true;
	}

	/**
	 * What is missing or wrong. A place that fails this is never put into a checkout by itself.
	 *
	 * @param list<SavedPlace> $others
	 *
	 * @return array<string, string>
	 */
	public function errors( SavedPlace $place, array $others = [] ): array {
		$location = $place->place();
		$errors   = [];
		$needed   = [
			'name'       => [ $place->name, __( 'Give this place a name, such as Home or Work.', 'cetech-woocommerce-delivery-engine' ) ],
			'first_name' => [ $place->address->recipient->first_name, __( 'Enter the first name of the person who receives the delivery.', 'cetech-woocommerce-delivery-engine' ) ],
			'last_name'  => [ $place->address->recipient->last_name, __( 'Enter the last name of the person who receives the delivery.', 'cetech-woocommerce-delivery-engine' ) ],
			'phone'      => [ preg_match( '/\d{6}/', (string) preg_replace( '/\D/', '', $place->address->recipient->phone ) ) ? 'ok' : '', __( 'Enter a phone number for the delivery.', 'cetech-woocommerce-delivery-engine' ) ],
			'country'    => [ $location->country_identity, __( 'Choose a country.', 'cetech-woocommerce-delivery-engine' ) ],
			'city'       => [ $location->city, __( 'Enter the town.', 'cetech-woocommerce-delivery-engine' ) ],
			'area'       => [ $location->area, __( 'Enter the area or neighbourhood.', 'cetech-woocommerce-delivery-engine' ) ],
			'address_1'  => [ $place->address->address_1, __( 'Enter the street and house number, or a landmark.', 'cetech-woocommerce-delivery-engine' ) ],
		];
		foreach ( $needed as $field => [ $value, $message ] ) {
			if ( '' === $value ) {
				$errors[ $field ] = $message;
			}
		}

		if ( ! isset( $errors['country'] ) ) {
			$errors += $this->place_errors( $location );
		}
		foreach ( $others as $other ) {
			if ( ! isset( $errors['name'] ) && $other->has_name( $place->name ) ) {
				/* translators: %s: name of a saved place, such as Home */
				$errors['name'] = sprintf( __( 'You already have a place called “%s”. Choose another name, so that you can tell them apart.', 'cetech-woocommerce-delivery-engine' ), $other->name );
			}
			if ( [] === $errors && $other->is_same_address_as( $place ) ) {
				/* translators: %s: name of a saved place, such as Home */
				$errors['address_1'] = sprintf( __( 'This address is already saved as “%s”.', 'cetech-woocommerce-delivery-engine' ), $other->name );
			}
		}
		if ( [] === $errors && count( $others ) >= self::MOST ) {
			/* translators: %d: number of places */
			$errors['name'] = sprintf( __( 'You can save up to %d places. Remove one that you no longer use first.', 'cetech-woocommerce-delivery-engine' ), self::MOST );
		}

		return $errors;
	}

	/** @return array<string, string> */
	private function place_errors( MatchingLocation $location ): array {
		$countries = function_exists( 'WC' ) && is_object( WC() ) && isset( WC()->countries ) ? WC()->countries->get_shipping_countries() : [];
		if ( ! isset( $countries[ $location->country_identity ] ) ) {
			return [ 'country' => __( 'This shop does not deliver to that country.', 'cetech-woocommerce-delivery-engine' ) ];
		}
		$states = WooCommerceRegions::native( $location->country_identity );
		if ( [] !== $states && ! isset( $states[ $location->state_identity ] ) ) {
			return [ 'state' => __( 'Choose the region.', 'cetech-woocommerce-delivery-engine' ) ];
		}
		$elsewhere = $this->regions?->town_elsewhere( $location ) ?? '';
		if ( '' !== $elsewhere ) {
			/* translators: 1: town, 2: region */
			return [ 'city' => sprintf( __( '%1$s is in %2$s. Please check the town and the region.', 'cetech-woocommerce-delivery-engine' ), $location->city, $elsewhere ) ];
		}

		return [];
	}

	/**
	 * The form sends words only. The keys of the place list stay while those words stay the same.
	 *
	 * @param array<string, mixed> $raw
	 *
	 * @return array<string, mixed>
	 */
	private function keep_key( array $raw, ?SavedPlace $known ): array {
		if ( null !== $known && '' === (string) ( $raw['canonical_location_key'] ?? '' ) && SavedPlace::from_input( $raw, $known->id )->place()->isSamePlaceAs( $known->place() ) ) {
			return [ 'canonical_location_key' => $known->place()->canonical_location_key, 'area_key' => $known->place()->area_key ] + $raw;
		}

		return $raw;
	}

	/** @param list<SavedPlace> $places */
	private function write( int $user_id, array $places ): void {
		if ( [] === $places ) {
			delete_user_meta( $user_id, self::USER_META_KEY );
			return;
		}
		// WordPress strips one level of slashes from what it stores.
		update_user_meta( $user_id, self::USER_META_KEY, wp_slash( array_map( static fn ( SavedPlace $place ): array => $place->to_array(), $places ) ) );
	}
}
