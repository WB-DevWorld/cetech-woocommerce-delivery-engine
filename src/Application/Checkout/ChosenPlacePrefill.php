<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Checkout;

use CetechDeliveryEngine\Application\Destination\CheckoutRegionMap;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;

/**
 * Opens the checkout with the place the shopper already chose on the product.
 *
 * Country, region and town only, never a street: the shopper types what is still missing. It writes
 * to WooCommerce's own customer, so the Classic form and the Checkout block both start from it.
 * An address that has a street is the shopper's own and stays as it is. A cart that goes to more
 * than one place fills in nothing, because no single place is right.
 *
 * It decides no price and changes no cart line. CheckoutDeliverySelectionValidator still checks the
 * address that is sent with the order.
 */
final class ChosenPlacePrefill {

	public function __construct( private ?CheckoutRegionMap $regions = null ) {
	}

	public function register(): void {
		add_action( 'template_redirect', [ $this, 'on_checkout_open' ], 5 );
	}

	public function on_checkout_open(): void {
		if ( ! function_exists( 'is_checkout' ) || ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) || ! function_exists( 'WC' ) ) {
			return;
		}

		// WooCommerce does not count a second page that holds the checkout block.
		if ( ! is_checkout() && ! ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) ) {
			return;
		}

		$wc = WC();
		if ( is_object( $wc ) && isset( $wc->cart, $wc->customer ) && is_object( $wc->cart ) && is_object( $wc->customer ) ) {
			$this->fill( $wc->customer, (array) $wc->cart->get_cart() );
		}
	}

	/**
	 * @param object                              $customer WC_Customer of this session.
	 * @param array<array-key, array<string, mixed>> $cart_items
	 */
	public function fill( object $customer, array $cart_items ): void {
		$place = $this->only_place( $cart_items );
		if ( ! $place instanceof MatchingLocation ) {
			return;
		}

		$changed = false;
		foreach ( [ 'shipping', 'billing' ] as $type ) {
			if ( '' === trim( (string) $customer->{"get_{$type}_address_1"}() ) ) {
				$changed = $this->fill_address( $customer, $type, $place ) || $changed;
			}
		}

		if ( $changed ) {
			$customer->save();
		}
	}

	/**
	 * @param array<array-key, array<string, mixed>> $cart_items
	 */
	private function only_place( array $cart_items ): ?MatchingLocation {
		$places = [];
		foreach ( $cart_items as $cart_item ) {
			$context = is_array( $cart_item ) ? CustomerCartContext::fromCartItem( $cart_item ) : null;
			if ( $context instanceof CustomerCartContext && $context->isDelivery() && $context->hasMatchingLocation() && $context->matching_location instanceof MatchingLocation ) {
				$places[] = $context->matching_location;
			}
		}

		return [] !== $places && 1 === MatchingLocation::countDistinctPlaces( $places ) ? $places[0] : null;
	}

	/** Writes each level the shopper chose. A level they did not choose is emptied only when it belonged to another place. */
	private function fill_address( object $customer, string $type, MatchingLocation $place ): bool {
		$levels = [
			'country'  => $place->country_identity,
			'state'    => $this->form_state( $place ),
			'city'     => $place->city,
			'postcode' => $place->postcode,
		];

		$changed = false;
		foreach ( $levels as $level => $chosen ) {
			$current = trim( (string) $customer->{"get_{$type}_{$level}"}() );
			if ( $chosen === $current || ( '' === $chosen && ! $changed ) ) {
				continue;
			}
			$customer->{"set_{$type}_{$level}"}( $chosen );
			$changed = true;
		}

		return $changed;
	}

	/** The region as the checkout form can hold it: a listed code, or free text where WooCommerce lists none. */
	private function form_state( MatchingLocation $place ): string {
		$wc     = function_exists( 'WC' ) ? WC() : null;
		$states = is_object( $wc ) && isset( $wc->countries ) && is_object( $wc->countries ) && method_exists( $wc->countries, 'get_states' )
			? $wc->countries->get_states( $place->country_identity )
			: [];

		if ( ! is_array( $states ) || [] === $states ) {
			return $place->state;
		}

		return isset( $states[ $place->state_identity ] ) ? $place->state_identity : ( $this->regions?->code_for( $place ) ?? '' );
	}
}
