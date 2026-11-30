<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;

/**
 * The site-wide shopping destination ("Deliver to", DE-CTX-007). Advisory only.
 *
 * It seeds new delivery choices (the product page's default destination). It never reads or
 * writes the cart, cart lines, the cart customer context or the delivery selection: lines already
 * added keep their own delivery details. Guests keep it in the WooCommerce session, signed-in
 * shoppers in user meta. Matching-level geography only, never a street address.
 */
final class ShoppingDestinationStore {

	public const SESSION_KEY = EmbedNames::DESTINATION_SESSION_KEY;

	public const USER_META_KEY = EmbedNames::DESTINATION_USER_META_KEY;

	public function __construct(
		private ?EmbedLocationPolicy $policy = null
	) {
	}

	public function get(): ?MatchingLocation {
		$raw     = null;
		$user_id = $this->signed_in_user();
		if ( $user_id > 0 && function_exists( 'get_user_meta' ) ) {
			$raw = get_user_meta( $user_id, self::USER_META_KEY, true );
		}

		if ( ! is_array( $raw ) || [] === $raw ) {
			$session = $this->session();
			$raw     = null !== $session && method_exists( $session, 'get' ) ? $session->get( self::SESSION_KEY ) : null;
		}

		if ( ! is_array( $raw ) ) {
			return null;
		}

		return $this->keep( MatchingLocation::fromArray( $raw ) );
	}

	/**
	 * Stores the destination and returns what was kept, or null when it fails validation (length
	 * caps, a WooCommerce allowed country, a listed region, a well-formed place key).
	 */
	public function save( MatchingLocation $location ): ?MatchingLocation {
		$kept = $this->keep( $location );
		if ( ! $kept instanceof MatchingLocation ) {
			return null;
		}

		$value   = EmbedLocationPolicy::to_storage( $kept );
		$user_id = $this->signed_in_user();
		if ( $user_id > 0 && function_exists( 'update_user_meta' ) ) {
			update_user_meta( $user_id, self::USER_META_KEY, $value );

			return $kept;
		}

		$session = $this->session();
		if ( null === $session || ! method_exists( $session, 'set' ) ) {
			return null;
		}

		// A guest who explicitly saves a destination gets a session, as WooCommerce does on add to cart.
		if ( method_exists( $session, 'has_session' ) && ! $session->has_session() && method_exists( $session, 'set_customer_session_cookie' ) ) {
			$session->set_customer_session_cookie( true );
		}
		$session->set( self::SESSION_KEY, $value );

		return $kept;
	}

	/** The same checks on the way in and on the way out. */
	private function keep( MatchingLocation $location ): ?MatchingLocation {
		$policy = $this->policy ?? new EmbedLocationPolicy();
		$valid  = $policy->validate_destination( $location );

		return $valid instanceof MatchingLocation ? $policy->accept( $valid ) : null;
	}

	private function signed_in_user(): int {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || ! function_exists( 'get_current_user_id' ) ) {
			return 0;
		}

		return max( 0, (int) get_current_user_id() );
	}

	private function session(): ?object {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}

		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->session ) || ! is_object( $wc->session ) ) {
			return null;
		}

		return $wc->session;
	}
}
