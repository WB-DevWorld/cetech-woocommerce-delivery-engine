<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\SavedPlaces;

use CetechDeliveryEngine\Application\Cart\BasketPlace;
use CetechDeliveryEngine\Domain\CustomerContext\LocationNormalizer;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\SavedPlace\SavedPlace;
use WP_Error;

/**
 * Refuses an order whose street belongs to one saved place while the basket goes to another.
 *
 * WooCommerce's address has no area, so Home's street in Osu passes for a basket that goes to Adenta in
 * the same town. That is the usual wrong address: the basket was moved and the form kept the old one.
 */
final class SavedPlaceGuard {

	/** A street as short as "-" or "A1" says nothing about the place. */
	private const SHORTEST_STREET = 4;

	public function __construct( private SavedPlaces $places ) {
	}

	public function register(): void {
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'check_classic' ], 12, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'check_blocks' ], 6, 2 );
	}

	/**
	 * @param mixed $data WooCommerce's cleaned fields.
	 * @param mixed $errors
	 */
	public function check_classic( $data, $errors ): void {
		$data    = is_array( $data ) ? $data : [];
		$street  = $data[ ( empty( $data['ship_to_different_address'] ) ? 'billing_' : 'shipping_' ) . 'address_1' ] ?? '';
		$message = $this->message( get_current_user_id(), is_scalar( $street ) ? (string) $street : '', BasketPlace::only() );
		if ( '' !== $message && $errors instanceof WP_Error ) {
			$errors->add( 'cetech_de_saved_place', $message );
		}
	}

	/**
	 * @param mixed $order
	 * @param mixed $request A PUT only keeps the half-filled form.
	 */
	public function check_blocks( $order, $request ): void {
		if ( $request instanceof \WP_REST_Request && 'PUT' === $request->get_method() ) {
			return;
		}
		$street  = is_object( $order ) && method_exists( $order, 'get_shipping_address_1' ) ? (string) $order->get_shipping_address_1() : '';
		$message = $this->message( get_current_user_id(), $street, BasketPlace::only() );
		if ( '' === $message ) {
			return;
		}
		$class = '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';
		throw class_exists( $class ) ? new $class( 'cetech_de_saved_place', $message, 400 ) : new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce escapes what it shows.
	}

	/** Why this order would go wrong, or nothing. */
	public function message( int $user_id, string $street, ?MatchingLocation $basket ): string {
		$typed = LocationNormalizer::addressIdentity( $street );
		if ( null === $basket || mb_strlen( $typed ) < self::SHORTEST_STREET ) {
			return '';
		}
		$elsewhere = null;
		foreach ( $this->places->of( $user_id ) as $place ) {
			if ( $place->address->address_1_identity !== $typed ) {
				continue;
			}
			if ( $basket->isSamePlaceAs( $place->place() ) ) {
				return '';
			}
			$elsewhere ??= $place;
		}

		return $elsewhere instanceof SavedPlace ? self::text( $street, $elsewhere->name, $elsewhere->place()->publicLocalityLabel(), $basket->publicLocalityLabel() ) : '';
	}

	/** With `%1$s` to `%4$s` as arguments, this is also the text that the checkout page shows beforehand. */
	public static function text( string $street, string $name, string $place, string $basket ): string {
		/* translators: 1: street address, 2: name of a saved place, such as Home, 3: its area and town, 4: place the basket goes to */
		return sprintf( __( '“%1$s” is your address “%2$s” in %3$s, but this order goes to %4$s. Pick the right saved place, or type the right address. If this street is in %4$s too, save it there under a name of its own first.', 'cetech-woocommerce-delivery-engine' ), $street, $name, $place, $basket );
	}
}
