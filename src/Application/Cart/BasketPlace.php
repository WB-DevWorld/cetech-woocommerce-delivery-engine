<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Cart;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\CustomerContext\LocationOfferQuoteProbe;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionValidatorInterface;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;

/**
 * One basket, one delivery place, unless the customer wants otherwise.
 *
 * The product page remembers the place for the next product. When the customer changes it while the
 * basket already goes somewhere else, the page says so and offers to send the whole basket to the
 * new place. This class answers "where does the basket go?" and moves the other items when asked.
 * Nothing moves unasked, except that an item saved without an area takes the area now given for the
 * same town: it is the same place, told more exactly.
 */
final class BasketPlace {

	public function __construct(
		private CartCustomerContextMutationService $mutation,
		private ProductDeliverySelectionValidatorInterface $selection_validator,
		private LocationOfferQuoteProbe $quote_probe
	) {
	}

	public function register(): void {
		// After WooCommerce's own totals (20), so the totals are counted once more only when something moved.
		add_action( 'woocommerce_add_to_cart', [ $this, 'on_added' ], 30, 1 );
	}

	/**
	 * Where the basket goes when that is not the given place, for the notice on the product page.
	 *
	 * @param array<array-key, mixed>|null $contents
	 *
	 * @return array{place: string, items: int}|null
	 */
	public static function elsewhere( ?MatchingLocation $location, ?array $contents = null ): ?array {
		$contents ??= self::live_contents();
		if ( ! $location instanceof MatchingLocation || '' === $location->city_identity ) {
			return null;
		}

		$places = [];
		$items  = 0;
		foreach ( $contents as $item ) {
			$place = self::movable_place( $item );
			if ( $place instanceof MatchingLocation && ! $place->isSamePlaceAs( $location ) ) {
				$places[ $place->publicLocalityLabel() ] = true;
				++$items;
			}
		}

		return [] === $places ? null : [ 'place' => implode( ' / ', array_keys( $places ) ), 'items' => $items ];
	}

	/**
	 * Sends every item of the basket to this place, or none: a customer who picked one saved address
	 * must not end up with two. Returns the names of the items that can't go there.
	 *
	 * @return list<string>
	 */
	public function move_all( MatchingLocation $place ): array {
		$outcome = $this->bring_along( self::live_contents(), '', $place, true );
		if ( $outcome['changed'] && [] === $outcome['stayed'] ) {
			$this->mutation->commitToCart( $outcome['contents'] );
		}

		return $outcome['stayed'];
	}

	/**
	 * The one place all items go to, when the address typed at checkout is meant for them. Null for a
	 * basket that is collected, goes to several places, or has an item with a street of its own.
	 *
	 * @param array<array-key, mixed>|null $contents
	 */
	public static function only( ?array $contents = null ): ?MatchingLocation {
		$places = [];
		foreach ( $contents ?? self::live_contents() as $item ) {
			$context = is_array( $item ) ? CustomerCartContext::fromCartItem( $item ) : null;
			if ( ! $context instanceof CustomerCartContext || ! $context->isDelivery() ) {
				continue;
			}
			$place = self::movable_place( $item );
			if ( null === $place ) {
				return null;
			}
			$places[] = $place;
		}

		return [] !== $places && 1 === MatchingLocation::countDistinctPlaces( $places ) ? $places[0] : null;
	}

	public function on_added( mixed $cart_item_key ): void {
		$contents = self::live_contents();
		$added    = is_array( $contents[ $cart_item_key ] ?? null ) ? $contents[ $cart_item_key ] : [];
		$context  = CustomerCartContext::fromCartItem( $added );
		if ( ! $context instanceof CustomerCartContext || ! $context->isDelivery() || ! $context->matching_location instanceof MatchingLocation || count( $contents ) < 2 ) {
			return;
		}

		$outcome = $this->bring_along( $contents, (string) $cart_item_key, $context->matching_location, self::move_requested() );
		if ( $outcome['changed'] ) {
			$this->mutation->commitToCart( $outcome['contents'] );
		}
		$this->tell( $context->matching_location, $outcome['moved'], $outcome['stayed'] );
	}

	/**
	 * @param array<string, array<string, mixed>> $contents
	 *
	 * @return array{contents: array<string, array<string, mixed>>, changed: bool, moved: list<string>, stayed: list<string>}
	 */
	public function bring_along( array $contents, string $added_key, MatchingLocation $place, bool $move ): array {
		$new_choice = CartDeliverySelectionSessionData::normalizeIntent( $contents[ $added_key ][ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null );
		$new_key    = (string) ( $new_choice['display_key'] ?? '' );
		$currency   = ShopCurrency::of_cart( 'GHS' );
		$working    = $contents;
		$changed    = false;
		$moved      = [];
		$stayed     = [];

		foreach ( $contents as $key => $item ) {
			$held = (string) $key === $added_key ? null : self::movable_place( $item );
			if ( ! $held instanceof MatchingLocation ) {
				continue;
			}
			$same = $held->isSamePlaceAs( $place );
			if ( $same ? '' !== $held->area_identity || '' === $place->area_identity : ! $move ) {
				continue;
			}

			$intent = CartDeliverySelectionSessionData::normalizeIntent( $item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null );
			$line   = $this->line_for( $item, $place, $currency, $same ? [ (string) ( $intent['display_key'] ?? '' ) ] : [ (string) ( $intent['display_key'] ?? '' ), $new_key ] );
			$result = null === $line ? null : $this->mutation->updateWholeLine( array_replace( $working, [ $key => $line ] ), (string) $key, CustomerCartContext::delivery( CustomerCartContext::fromCartItem( $line )?->delivery_offer_id, $place ) );
			if ( null === $result || ! $result->ok ) {
				if ( ! $same ) {
					$stayed[] = self::name( $item );
				}
				continue;
			}

			$working = $result->contents;
			$changed = true;
			if ( ! $same ) {
				$moved[] = self::name( $item );
			}
		}

		return [ 'contents' => $working, 'changed' => $changed, 'moved' => $moved, 'stayed' => $stayed ];
	}

	/**
	 * The line with the first of these options that this product offers and that serves the place.
	 *
	 * @param array<string, mixed> $item
	 * @param list<string>         $display_keys
	 *
	 * @return array<string, mixed>|null
	 */
	private function line_for( array $item, MatchingLocation $place, string $currency, array $display_keys ): ?array {
		$variation_id = (int) ( $item['variation_id'] ?? 0 );
		foreach ( array_unique( array_filter( $display_keys ) ) as $display_key ) {
			$choice = $this->selection_validator->validate( (int) ( $item['product_id'] ?? 0 ), $variation_id > 0 ? $variation_id : null, $display_key );
			if ( ! $choice->valid || ! is_array( $choice->intent ) || ! is_array( $choice->matched_option ) ) {
				continue;
			}
			if ( $this->quote_probe->offer_quotes_for_location( (int) ( $choice->intent['delivery_offer_id'] ?? 0 ), $place, $currency ) ) {
				return CartDeliveryReselectionService::reselect_line( $item, $choice->intent, $choice->matched_option );
			}
		}

		return null;
	}

	/** The place of a delivery item, or null for pickup and for an item with a street address of its own. */
	private static function movable_place( mixed $item ): ?MatchingLocation {
		$context = is_array( $item ) ? CustomerCartContext::fromCartItem( $item ) : null;
		if ( ! $context instanceof CustomerCartContext || ! $context->isDelivery() || ! $context->hasMatchingLocation() || ! empty( $item[ CartDeliverySelectionCapture::CART_NEEDS_RESELECTION_KEY ] ) ) {
			return null;
		}

		return $context->hasCompleteDeliveryAddress() && ! isset( $item[ CustomerCartContext::FOLLOWS_CHECKOUT_KEY ] ) ? null : $context->matching_location;
	}

	/**
	 * @param list<string> $moved
	 * @param list<string> $stayed
	 */
	private function tell( MatchingLocation $place, array $moved, array $stayed ): void {
		if ( ! function_exists( 'wc_add_notice' ) ) {
			return;
		}
		if ( [] !== $moved ) {
			/* translators: 1: place, 2: product names */
			wc_add_notice( esc_html( sprintf( __( 'Your basket now goes to %1$s, also: %2$s. Please check the delivery price in your cart.', 'cetech-woocommerce-delivery-engine' ), $place->publicLocalityLabel(), implode( ', ', array_unique( $moved ) ) ) ), 'notice' );
		}
		if ( [] !== $stayed ) {
			/* translators: 1: place, 2: product names */
			wc_add_notice( esc_html( sprintf( __( 'These items cannot be delivered to %1$s in the same way and keep their earlier place: %2$s. You can change them in your cart.', 'cetech-woocommerce-delivery-engine' ), $place->publicLocalityLabel(), implode( ', ', array_unique( $stayed ) ) ) ), 'notice' );
		}
	}

	private static function move_requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce's own add-to-cart form.
		$posted = isset( $_POST[ CartDeliverySelectionCapture::POST_MOVE_BASKET ] ) && '1' === (string) $_POST[ CartDeliverySelectionCapture::POST_MOVE_BASKET ];

		return (bool) apply_filters( 'cetech_de_submitted_move_basket', $posted );
	}

	/** @param array<string, mixed> $item */
	private static function name( array $item ): string {
		$data = $item['data'] ?? null;

		return is_object( $data ) && method_exists( $data, 'get_name' ) ? trim( wp_strip_all_tags( (string) $data->get_name() ) ) : '';
	}

	/** @return array<string, array<string, mixed>> */
	private static function live_contents(): array {
		$cart = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->cart ?? null ) : null;

		return is_object( $cart ) && method_exists( $cart, 'get_cart' ) ? (array) $cart->get_cart() : [];
	}
}
