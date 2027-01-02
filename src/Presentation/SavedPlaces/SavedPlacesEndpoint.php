<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\SavedPlaces;

use CetechDeliveryEngine\Application\Cart\BasketPlace;
use CetechDeliveryEngine\Application\Destination\CheckoutRegionMap;
use CetechDeliveryEngine\Application\SavedPlaces\SavedPlaces;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\CustomerContext\WooCommerceRegions;
use CetechDeliveryEngine\Domain\SavedPlace\SavedPlace;

/**
 * AJAX for the signed-in customer's own places, on the product page and at checkout.
 *
 * `list` reads them, `pick` remembers the one picked on a product page, `move` sends the basket to one,
 * and `save` keeps the address typed at checkout. The places are never printed in a page, because a
 * page cache may store it. Every answer carries the whole list again, with what the basket does now.
 */
final class SavedPlacesEndpoint {

	public const ACTION = 'cetech_de_saved_places';

	/** @param \Closure(MatchingLocation): list<string> $move_basket The names of the items that can't go there. */
	public function __construct(
		private SavedPlaces $places,
		private ?CheckoutRegionMap $regions,
		private \Closure $move_basket
	) {
	}

	public function register(): void {
		// Only for signed-in customers: there is no nopriv action.
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
	}

	public function handle(): void {
		nocache_headers();
		if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'This page was open for a long time. Please reload it and try again.', 'cetech-woocommerce-delivery-engine' ) ], 403 );
		}
		$request = wp_unslash( $_POST );
		$answer  = $this->respond( get_current_user_id(), is_array( $request ) ? $request : [] );
		$answer['ok'] ? wp_send_json_success( $answer['data'] ) : wp_send_json_error( $answer['data'], 400 );
	}

	/**
	 * @param array<string, mixed> $request Unslashed request fields.
	 *
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	public function respond( int $user_id, array $request ): array {
		$id = is_string( $request['place'] ?? null ) ? $request['place'] : '';

		return match ( $request['do'] ?? '' ) {
			'list'  => [ 'ok' => $user_id > 0, 'data' => $this->overview( $user_id, 'checkout' === ( $request['on'] ?? '' ) ) ],
			'pick'  => $this->pick( $user_id, $id ),
			'move'  => $this->move( $user_id, $id ),
			'save'  => $this->save( $user_id, $request ),
			default => [ 'ok' => false, 'data' => [ 'message' => '' ] ],
		};
	}

	/** @return array{ok: bool, data: array<string, mixed>} */
	private function pick( int $user_id, string $id ): array {
		$place = $this->places->find( $user_id, $id );
		if ( null === $place ) {
			return $this->gone();
		}
		$this->session()?->set( SavedPlaces::PICKED_SESSION_KEY, $place->id );

		return [ 'ok' => true, 'data' => $this->overview( $user_id ) ];
	}

	/** @return array{ok: bool, data: array<string, mixed>} */
	private function move( int $user_id, string $id ): array {
		$place = $this->places->find( $user_id, $id );
		if ( null === $place || [] !== $this->places->errors( $place ) ) {
			return $this->gone();
		}
		$stayed = ( $this->move_basket )( $place->place() );
		if ( [] !== $stayed ) {
			return [
				'ok'   => false,
				'data' => [
					/* translators: 1: name of a saved place, such as Work, 2: product names */
					'message' => sprintf( __( 'Nothing was changed, because this cannot be delivered to %1$s: %2$s. Choose another place, or change the item in your cart.', 'cetech-woocommerce-delivery-engine' ), $place->name, implode( ', ', array_unique( $stayed ) ) ),
				] + $this->overview( $user_id ),
			];
		}

		return [ 'ok' => true, 'data' => $this->overview( $user_id ) ];
	}

	/**
	 * @param array<string, mixed> $request
	 *
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	private function save( int $user_id, array $request ): array {
		$raw    = null === $this->regions ? $request : $this->regions->translate( $request );
		$basket = BasketPlace::only();
		if ( $basket instanceof MatchingLocation && null !== $basket->withArea( '' )->narrowedTo( MatchingLocation::fromInput( [ 'area' => '' ] + $raw ) ) ) {
			// WooCommerce's form has no area. The customer gave it on the product, for this same town.
			$raw = [ 'state' => $basket->state, 'city' => $basket->city, 'area' => $basket->area, 'area_key' => $basket->area_key, 'canonical_location_key' => $basket->canonical_location_key ] + $raw;
		}
		$result = $this->places->save( $user_id, [ 'usual' => false ] + $raw );
		if ( [] !== $result['errors'] ) {
			return [ 'ok' => false, 'data' => [ 'message' => implode( ' ', $result['errors'] ), 'fields' => array_keys( $result['errors'] ) ] ];
		}

		return [ 'ok' => true, 'data' => $this->overview( $user_id ) ];
	}

	/** @return array<string, mixed> */
	private function overview( int $user_id, bool $for_checkout = false ): array {
		$basket  = self::basket();
		$session = $this->session();
		$picked  = $session?->get( SavedPlaces::PICKED_SESSION_KEY );
		$rows    = [];
		$propose = '';
		foreach ( $this->places->of( $user_id ) as $place ) {
			$complete = [] === $this->places->errors( $place );
			$fits     = $basket['place'] instanceof MatchingLocation && $basket['place']->isSamePlaceAs( $place->place() );
			$rows[]   = $place->to_array() + [
				'complete'       => $complete,
				'fits'           => $fits,
				'region'         => $this->region( $place ),
				'checkout_state' => $this->checkout_state( $place ),
			];
			if ( $for_checkout && $complete && $fits && $place->id === $picked ) {
				$propose = $place->id;
			}
		}
		// Filled in once. What the customer changes afterwards is theirs, also after a reload.
		if ( $for_checkout && null !== $picked ) {
			$session?->set( SavedPlaces::PICKED_SESSION_KEY, null );
		}

		return [ 'places' => $rows, 'propose' => $propose, 'basket' => [ 'mode' => $basket['mode'], 'label' => $basket['label'], 'area' => $basket['place']->area ?? '' ] ];
	}

	/**
	 * Where the basket goes: `none` (collected, or an item has a street address of its own, so there is
	 * nothing to pick at checkout), `one` or `several`.
	 *
	 * @param array<array-key, mixed>|null $contents
	 *
	 * @return array{mode: string, label: string, place: ?MatchingLocation}
	 */
	public static function basket( ?array $contents = null ): array {
		$cart     = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->cart ?? null ) : null;
		$contents = $contents ?? ( is_object( $cart ) ? (array) $cart->get_cart() : [] );
		$only     = BasketPlace::only( $contents );
		if ( null !== $only ) {
			return [ 'mode' => 'one', 'label' => $only->publicLocalityLabel(), 'place' => $only ];
		}

		$labels = [];
		foreach ( $contents as $item ) {
			$context = is_array( $item ) ? CustomerCartContext::fromCartItem( $item ) : null;
			if ( $context instanceof CustomerCartContext && $context->isDelivery() ) {
				if ( null === BasketPlace::only( [ $item ] ) ) {
					return [ 'mode' => 'none', 'label' => '', 'place' => null ];
				}
				$labels[] = $context->matching_location?->publicLocalityLabel() ?? '';
			}
		}

		return [ 'mode' => [] === $labels ? 'none' : 'several', 'label' => implode( ' / ', array_unique( $labels ) ), 'place' => null ];
	}

	private function region( SavedPlace $place ): string {
		$regions = WooCommerceRegions::native( $place->place()->country_identity );

		return html_entity_decode( (string) ( $regions[ $place->place()->state_identity ] ?? $place->place()->state ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** The region as the checkout form can hold it; another plugin may have put its own towns there. */
	private function checkout_state( SavedPlace $place ): string {
		$country = $place->place()->country_identity;
		$states  = function_exists( 'WC' ) && is_object( WC() ) && isset( WC()->countries ) ? WC()->countries->get_states( $country ) : [];
		if ( ! is_array( $states ) || [] === $states || isset( $states[ $place->place()->state_identity ] ) ) {
			return $place->place()->state;
		}

		return $this->regions?->code_for( $place->place() ) ?? '';
	}

	/** @return array{ok: false, data: array<string, mixed>} */
	private function gone(): array {
		return [ 'ok' => false, 'data' => [ 'message' => __( 'This saved place cannot be used. Please check it in your account.', 'cetech-woocommerce-delivery-engine' ) ] ];
	}

	private function session(): ?object {
		$session = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->session ?? null ) : null;

		return is_object( $session ) ? $session : null;
	}
}
