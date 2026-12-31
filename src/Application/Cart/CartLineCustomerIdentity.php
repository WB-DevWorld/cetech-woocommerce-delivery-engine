<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Cart;

use CetechDeliveryEngine\Application\Selector\ProductDeliveryOptionsBuilder;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * Customer-owned cart-line identity used for WooCommerce cart IDs and merging.
 *
 * Admin-derived configuration versions, labels, ETA, fingerprints and hashes
 * must not permanently force duplicate cart lines. Different customer-owned
 * fulfilment contexts must remain separate.
 */
final class CartLineCustomerIdentity {

	/** @var list<string> */
	public const CUSTOMER_LOCATION_INTENT_KEYS = [
		'customer_location',
		'customer_location_id',
		'location_id',
		'per_item_location',
	];

	public const CART_LOCATION_KEY = 'cetech_de_customer_location';

	/**
	 * @param array<string, mixed> $cart_item_data
	 */
	public static function isDeliveryEngineKey( string $key ): bool {
		return str_starts_with( $key, 'cetech_de_' );
	}

	/**
	 * Stable identity string: fulfilment choice + offer/pickup + per-item location.
	 *
	 * @param array<string, mixed> $intent
	 * @param array<string, mixed> $cart_item_data
	 */
	public static function identityString( array $intent, array $cart_item_data = [] ): string {
		$context = CustomerCartContext::fromCartItem( $cart_item_data );
		$choice  = sanitize_key(
			(string) ( $context?->fulfilment_choice ?? $intent['fulfilment_choice'] ?? '' )
		);

		if ( '' === $choice ) {
			return '';
		}

		$offer_segment = 'none';

		if ( FulfilmentChoice::StorePickup->value === $choice ) {
			if ( $context instanceof CustomerCartContext ) {
				$offer_segment = $context->isPickupComplete()
					? 'p' . (string) $context->pickup_location_id
					: 'pickup_incomplete';
			} else {
				$offer_segment = 'pickup';
			}
		} else {
			$offer_id = $context?->delivery_offer_id;
			if ( ! is_int( $offer_id ) || $offer_id <= 0 ) {
				$offer_id = isset( $intent['delivery_offer_id'] ) ? (int) $intent['delivery_offer_id'] : 0;
			}
			$offer_segment = $offer_id > 0 ? (string) $offer_id : 'none';
		}

		$location = $context instanceof CustomerCartContext
			? $context->cartLocationIdentitySegment()
			: self::legacyLocationHash( $intent, $cart_item_data );

		// A line that follows the checkout form must not merge with one that has the same address of its own.
		$follows = $cart_item_data[ CustomerCartContext::FOLLOWS_CHECKOUT_KEY ] ?? null;
		$suffix  = is_array( $follows ) ? '|c' . MatchingLocation::fromArray( $follows )->identity() : '';

		return $choice . '|' . $offer_segment . '|' . $location . $suffix;
	}

	/**
	 * @param array<string, mixed> $intent
	 * @param array<string, mixed> $cart_item_data
	 */
	public static function locationToken( array $intent, array $cart_item_data = [] ): string {
		$context = CustomerCartContext::fromCartItem( $cart_item_data );

		if ( $context instanceof CustomerCartContext ) {
			return $context->cartLocationIdentitySegment();
		}

		return self::legacyLocationHash( $intent, $cart_item_data );
	}

	/**
	 * Legacy cartstate fixture location: hash only, never raw JSON in the cart id.
	 *
	 * @param array<string, mixed> $intent
	 * @param array<string, mixed> $cart_item_data
	 */
	private static function legacyLocationHash( array $intent, array $cart_item_data ): string {
		$raw = $cart_item_data[ self::CART_LOCATION_KEY ] ?? null;
		$seed = '';

		if ( is_scalar( $raw ) && '' !== $raw ) {
			$seed = sanitize_text_field( (string) $raw );
		}

		if ( '' === $seed ) {
			foreach ( self::CUSTOMER_LOCATION_INTENT_KEYS as $key ) {
				if ( ! isset( $intent[ $key ] ) || '' === $intent[ $key ] || is_array( $intent[ $key ] ) || is_object( $intent[ $key ] ) ) {
					continue;
				}

				$seed = sanitize_text_field( (string) $intent[ $key ] );

				if ( '' !== $seed ) {
					break;
				}
			}
		}

		return '' === $seed ? '' : hash( 'sha256', strtolower( $seed ) );
	}

	/**
	 * Copy customer-owned location fields from a stored intent onto a refreshed intent.
	 *
	 * @param array<string, mixed> $fresh_intent
	 * @param array<string, mixed> $stored_intent
	 *
	 * @return array<string, mixed>
	 */
	public static function overlayCustomerOwned( array $fresh_intent, array $stored_intent ): array {
		$issued_at = sanitize_text_field( (string) ( $stored_intent['issued_at'] ?? '' ) );

		if ( '' !== $issued_at ) {
			$fresh_intent['issued_at'] = $issued_at;
		}

		foreach ( self::CUSTOMER_LOCATION_INTENT_KEYS as $key ) {
			if ( ! array_key_exists( $key, $stored_intent ) ) {
				continue;
			}

			$value = $stored_intent[ $key ];

			if ( null === $value || '' === $value ) {
				continue;
			}

			$fresh_intent[ $key ] = is_scalar( $value )
				? sanitize_text_field( (string) $value )
				: $value;
		}

		return $fresh_intent;
	}

	/**
	 * Align a stored intent with a newly committed customer context (COR-025).
	 *
	 * The choice, offer and Pickup endpoint follow the context, and the display key is
	 * rewritten to name that offer or endpoint, so the next reconciliation resolves the
	 * live option for the committed choice instead of the previous one.
	 *
	 * @param array<string, mixed> $intent
	 *
	 * @return array<string, mixed>
	 */
	public static function alignIntentWithContext( array $intent, CustomerCartContext $context ): array {
		$availability = sanitize_key( (string) ( $intent['fulfilment_availability'] ?? '' ) );
		$intent['fulfilment_choice'] = $context->fulfilment_choice;

		if ( $context->isPickup() ) {
			$intent['delivery_offer_id'] = null;
			$endpoint                    = (int) ( $context->pickup_location_id ?? 0 );

			if ( $endpoint > 0 ) {
				$intent['pickup_location_id'] = $endpoint;
				if ( '' !== $availability ) {
					$intent['display_key'] = ProductDeliveryOptionsBuilder::formatDisplayKey( $availability, FulfilmentChoice::StorePickup->value, 'p' . (string) $endpoint );
				}
			} else {
				unset( $intent['pickup_location_id'] );
			}

			return $intent;
		}

		unset( $intent['pickup_location_id'] );

		if ( null !== $context->delivery_offer_id && $context->delivery_offer_id > 0 ) {
			$intent['delivery_offer_id'] = $context->delivery_offer_id;
			if ( '' !== $availability ) {
				$intent['display_key'] = ProductDeliveryOptionsBuilder::formatDisplayKey( $availability, FulfilmentChoice::Delivery->value, (string) $context->delivery_offer_id );
			}
		}

		return $intent;
	}

	/**
	 * Copy customer-owned destination context onto a refreshed cart line.
	 *
	 * @param array<string, mixed> $fresh_item
	 * @param array<string, mixed> $stored_item
	 *
	 * @return array<string, mixed>
	 */
	public static function overlayCustomerContext( array $fresh_item, array $stored_item ): array {
		$context = CustomerCartContext::fromCartItem( $stored_item );

		if ( $context instanceof CustomerCartContext ) {
			return $context->applyToCartItem( $fresh_item );
		}

		if ( isset( $stored_item[ CustomerCartContext::CART_KEY ] ) ) {
			$fresh_item[ CustomerCartContext::CART_KEY ] = $stored_item[ CustomerCartContext::CART_KEY ];
		}

		return $fresh_item;
	}

	/**
	 * WooCommerce cart ID using customer-owned DE context instead of admin fingerprints.
	 *
	 * @param array<string, mixed> $variation
	 * @param array<string, mixed> $cart_item_data
	 */
	public static function generateCartId( int $product_id, int $variation_id, array $variation, array $cart_item_data ): string {
		$id_parts = [ (string) $product_id ];

		if ( 0 !== $variation_id ) {
			$id_parts[] = (string) $variation_id;
		}

		if ( [] !== $variation ) {
			$variation_key = '';

			foreach ( $variation as $key => $value ) {
				$variation_key .= trim( (string) $key ) . trim( (string) $value );
			}

			$id_parts[] = $variation_key;
		}

		$intent = [];

		if ( isset( $cart_item_data[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ) && is_array( $cart_item_data[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ) ) {
			$normalized = CartDeliverySelectionSessionData::normalizeIntent(
				$cart_item_data[ CartDeliverySelectionCapture::CART_SELECTION_KEY ]
			);
			$intent = is_array( $normalized ) ? $normalized : $cart_item_data[ CartDeliverySelectionCapture::CART_SELECTION_KEY ];
		}

		$identity = self::identityString( $intent, $cart_item_data );

		if ( '' !== $identity ) {
			$id_parts[] = $identity;
		}

		$other = '';

		foreach ( $cart_item_data as $key => $value ) {
			if ( self::isDeliveryEngineKey( (string) $key ) ) {
				continue;
			}

			if ( is_array( $value ) || is_object( $value ) ) {
				$value = http_build_query( (array) $value );
			}

			$other .= trim( (string) $key ) . trim( (string) $value );
		}

		if ( '' !== $other ) {
			$id_parts[] = $other;
		}

		return md5( implode( '_', $id_parts ) );
	}

	/**
	 * Extra cart-item data keys that WooCommerce includes in generate_cart_id().
	 *
	 * @param array<string, mixed> $cart_item
	 *
	 * @return array<string, mixed>
	 */
	public static function extraItemData( array $cart_item ): array {
		$skip = [
			'key',
			'product_id',
			'variation_id',
			'variation',
			'quantity',
			'data',
			'data_hash',
			'line_tax_data',
			'line_subtotal',
			'line_subtotal_tax',
			'line_total',
			'line_tax',
			// WoodMart writes it on a line that got a quantity price. More of the same choice belongs on that line.
			'wd_is_dynamic_discount',
		];

		$extra = [];

		foreach ( $cart_item as $key => $value ) {
			if ( in_array( (string) $key, $skip, true ) ) {
				continue;
			}

			if ( is_object( $value ) ) {
				continue;
			}

			$extra[ (string) $key ] = $value;
		}

		return $extra;
	}

	/**
	 * @param array<string, mixed> $cart_item
	 */
	public static function cartIdFromItem( array $cart_item ): string {
		return self::generateCartId(
			(int) ( $cart_item['product_id'] ?? 0 ),
			(int) ( $cart_item['variation_id'] ?? 0 ),
			is_array( $cart_item['variation'] ?? null ) ? $cart_item['variation'] : [],
			self::extraItemData( $cart_item )
		);
	}
}
