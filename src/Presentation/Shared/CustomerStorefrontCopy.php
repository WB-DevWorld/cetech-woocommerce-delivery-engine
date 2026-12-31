<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Shared;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionSessionData;
use CetechDeliveryEngine\Application\Pickup\PickupLocationAddressFormatter;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * Customer-facing storefront copy shared by Classic and Blocks.
 *
 * Presentation only. Does not change quoting, identity, or address authority.
 *
 * M3 (DE-PROMISE): while `enable_promised_dates` is on, a Delivery line's estimate segment is the
 * promised window from PromiseDateSurfaces when one applies (the checkout plan per cart line, the
 * cart line inside its PromiseCartLineScope); otherwise, and always with the switch off, it is the
 * stored M2 text.
 */
final class CustomerStorefrontCopy {

	private function __construct() {
	}

	public static function delivery_and_pickup(): string {
		return __( 'Delivery & pickup', 'cetech-woocommerce-delivery-engine' );
	}

	public static function where_do_you_want_this_item(): string {
		return __( 'Where do you want this item?', 'cetech-woocommerce-delivery-engine' );
	}

	public static function select_city_town_for_exact_fee(): string {
		return __( 'Enter your City / Town to see the delivery price.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function select_region_for_exact_fee(): string {
		return __( 'Select your Region / State to see the delivery price.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function enter_area_for_exact_fee(): string {
		return __( 'Enter your area or neighbourhood to see the delivery price.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function area_label(): string {
		return __( 'Area / Neighbourhood', 'cetech-woocommerce-delivery-engine' );
	}

	public static function area_hint(): string {
		return __( 'For example Osu. No area name? Write a landmark near you.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function delivery(): string {
		return __( 'Delivery', 'cetech-woocommerce-delivery-engine' );
	}

	public static function store_pickup(): string {
		return __( 'Store Pickup', 'cetech-woocommerce-delivery-engine' );
	}

	public static function delivery_fee(): string {
		return __( 'Delivery fee', 'cetech-woocommerce-delivery-engine' );
	}

	public static function delivery_fee_line( string $price_text ): string {
		$price_text = trim( $price_text );
		if ( '' === $price_text ) {
			return '';
		}
		if ( 0 === strcasecmp( $price_text, __( 'Free', 'cetech-woocommerce-delivery-engine' ) ) ) {
			return $price_text;
		}
		if ( str_starts_with( strtolower( $price_text ), strtolower( self::delivery_fee() ) ) ) {
			return $price_text;
		}

		return self::delivery_fee() . ': ' . $price_text;
	}

	public static function change(): string {
		return __( 'Change', 'cetech-woocommerce-delivery-engine' );
	}

	public static function free(): string {
		return __( 'Free', 'cetech-woocommerce-delivery-engine' );
	}

	public static function pickup_not_available(): string {
		return __( 'Store pickup is not available for this product', 'cetech-woocommerce-delivery-engine' );
	}

	public static function delivery_not_available(): string {
		return __( 'Delivery is not available for this product', 'cetech-woocommerce-delivery-engine' );
	}

	public static function choice_not_available( string $fulfilment_choice ): string {
		return FulfilmentChoice::StorePickup->value === $fulfilment_choice
			? self::pickup_not_available()
			: self::delivery_not_available();
	}

	public static function address_needed(): string {
		return __( 'Address needed', 'cetech-woocommerce-delivery-engine' );
	}

	public static function edit_delivery_details(): string {
		return __( 'Edit delivery details', 'cetech-woocommerce-delivery-engine' );
	}

	public static function edit_pickup_details(): string {
		return __( 'Edit pickup details', 'cetech-woocommerce-delivery-engine' );
	}

	public static function change_destination(): string {
		return __( 'Change destination', 'cetech-woocommerce-delivery-engine' );
	}

	public static function destination(): string {
		return __( 'Destination', 'cetech-woocommerce-delivery-engine' );
	}

	public static function delivery_method(): string {
		return __( 'Delivery method', 'cetech-woocommerce-delivery-engine' );
	}

	public static function delivery_address(): string {
		return __( 'Delivery address', 'cetech-woocommerce-delivery-engine' );
	}

	public static function address_line_1(): string {
		return __( 'Address line 1', 'cetech-woocommerce-delivery-engine' );
	}

	public static function address_line_2_optional(): string {
		return __( 'Address line 2 (optional)', 'cetech-woocommerce-delivery-engine' );
	}

	public static function recipient_details_optional(): string {
		return __( 'Recipient details (optional)', 'cetech-woocommerce-delivery-engine' );
	}

	public static function apply_to_quantity(): string {
		return __( 'Apply to quantity', 'cetech-woocommerce-delivery-engine' );
	}

	public static function save_delivery_details(): string {
		return __( 'Save delivery details', 'cetech-woocommerce-delivery-engine' );
	}

	public static function cancel(): string {
		return __( 'Cancel', 'cetech-woocommerce-delivery-engine' );
	}

	public static function apply_to_all_n( int $quantity ): string {
		$quantity = max( 1, $quantity );

		return sprintf(
			/* translators: %d: quantity */
			__( 'Apply to all %d items', 'cetech-woocommerce-delivery-engine' ),
			$quantity
		);
	}

	/**
	 * D2: every delivery line carries one control, "Change", whatever its state.
	 * The address-needed badge, not the control label, tells the customer what is missing.
	 */
	public static function editor_action_label( string $fulfilment_choice, bool $address_complete ): string {
		unset( $fulfilment_choice, $address_complete );

		return self::change();
	}

	public static function your_deliveries(): string {
		return __( 'Your deliveries', 'cetech-woocommerce-delivery-engine' );
	}

	public static function add_delivery_address(): string {
		return __( 'Add delivery address', 'cetech-woocommerce-delivery-engine' );
	}

	public static function use_my_checkout_address(): string {
		return __( 'Use my checkout address', 'cetech-woocommerce-delivery-engine' );
	}

	public static function checkout_address_elsewhere( string $product, string $place ): string {
		return sprintf(
			/* translators: 1: product name, 2: the place chosen on the product page, such as "Accra" */
			__( '“%1$s” was chosen for delivery to %2$s, but your checkout address is somewhere else. Use an address in %2$s, or change the delivery of this item in your cart.', 'cetech-woocommerce-delivery-engine' ),
			$product,
			$place
		);
	}

	public static function town_in_other_region( string $town, string $town_region, string $address_region ): string {
		return sprintf(
			/* translators: 1: the town the customer typed, 2: the region it lies in, 3: the region in the customer's address */
			__( '%1$s is in %2$s, but your address says %3$s. Please correct the region or the town. If you live in a smaller place called %1$s in %3$s, write the nearest larger town as your town, and %1$s in the street address.', 'cetech-woocommerce-delivery-engine' ),
			$town,
			$town_region,
			$address_region
		);
	}

	public static function checkout_address_not_served( string $product ): string {
		return sprintf(
			/* translators: %s: product name */
			__( '“%s” cannot be delivered to your checkout address with the delivery option you chose. Use another address, or change the delivery of this item in your cart.', 'cetech-woocommerce-delivery-engine' ),
			$product
		);
	}

	public static function change_delivery_in_cart(): string {
		return __( 'Change delivery in the cart', 'cetech-woocommerce-delivery-engine' );
	}

	public static function items_keep_own_address(): string {
		return __( 'Items with their own delivery address will keep that address.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function native_lines_use_checkout_address(): string {
		return __( 'Items without a delivery option ship to your checkout shipping address.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function multi_destination(): string {
		return __( 'Your items will be delivered to different locations.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function mixed_fulfilment(): string {
		return __( 'This order includes Store Pickup and Delivery.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function use_for_all_delivery_items(): string {
		return __( 'Use this address for all delivery items', 'cetech-woocommerce-delivery-engine' );
	}

	public static function delivery_choices(): string {
		return __( 'Delivery', 'cetech-woocommerce-delivery-engine' );
	}

	public static function delivery_to( string $locality ): string {
		$locality = trim( $locality );

		if ( '' === $locality ) {
			return self::delivery();
		}

		return sprintf(
			/* translators: %s: city or locality */
			__( 'Delivery to %s', 'cetech-woocommerce-delivery-engine' ),
			$locality
		);
	}

	public static function pickup_at( string $location ): string {
		$location = trim( $location );

		if ( '' === $location ) {
			return self::store_pickup();
		}

		return sprintf(
			/* translators: %s: pickup location name */
			__( 'Store Pickup — %s', 'cetech-woocommerce-delivery-engine' ),
			$location
		);
	}

	public static function incomplete_address( int $count ): string {
		$count = max( 1, $count );

		return sprintf(
			/* translators: %d: number of items missing a delivery address */
			_n(
				'Complete the delivery address for %d item before placing your order.',
				'Complete the delivery address for %d items before placing your order.',
				$count,
				'cetech-woocommerce-delivery-engine'
			),
			$count
		);
	}

	public static function compact_estimate( string $estimate_text ): string {
		return DeliveryPresentationLabels::strip_estimated_prefix( $estimate_text );
	}

	public static function locality_estimate_line( string $locality, string $estimate_text ): string {
		$locality = trim( $locality );
		$estimate = self::compact_estimate( $estimate_text );

		if ( '' !== $locality && '' !== $estimate ) {
			return $locality . ' · ' . $estimate;
		}

		if ( '' !== $locality ) {
			return $locality;
		}

		return $estimate;
	}

	/**
	 * Compact closed cart-line summary.
	 *
	 * @param array<string, string|null> $summary
	 *
	 * @return array{kicker: string, title: string, meta: string, is_pickup: bool}
	 */
	public static function cart_line_summary( string $choice, array $summary, string $locality ): array {
		$summary   = PromiseDateSurfaces::scoped_summary( $summary );
		$is_pickup = FulfilmentChoice::StorePickup->value === $choice;
		$estimate  = self::compact_estimate( (string) ( $summary['estimate_text'] ?? '' ) );

		if ( $is_pickup ) {
			$title = trim( (string) ( $summary['pickup_location_label'] ?? $summary['delivery_offer_public_label'] ?? '' ) );
			if ( '' === $title ) {
				$title = self::store_pickup();
			}

			return [
				'kicker'    => self::store_pickup(),
				'title'     => $title,
				'meta'      => '' !== $estimate ? $estimate : '',
				'is_pickup' => true,
			];
		}

		$offer = trim( (string) ( $summary['delivery_offer_public_label'] ?? '' ) );

		return [
			'kicker'    => '',
			'title'     => '' !== $offer ? $offer : self::delivery(),
			'meta'      => self::locality_estimate_line( $locality, (string) ( $summary['estimate_text'] ?? '' ) ),
			'is_pickup' => false,
		];
	}

	/**
	 * D2 compact selection line: "<offer> · <locality> · <estimate> · <fee>" for Delivery,
	 * "Store Pickup — <location> · <readiness> · <fee>" for pickup. Segments without a value are omitted.
	 *
	 * @param array<string, string|null> $summary
	 *
	 * @return list<string>
	 */
	public static function selection_line_segments( string $choice, array $summary, string $locality, string $price_text ): array {
		$summary  = PromiseDateSurfaces::scoped_summary( $summary );
		$estimate = self::compact_estimate( (string) ( $summary['estimate_text'] ?? '' ) );
		$price    = trim( $price_text );
		$segments = [];

		if ( FulfilmentChoice::StorePickup->value === $choice ) {
			$location   = trim( (string) ( $summary['pickup_location_label'] ?? '' ) );
			$location   = '' !== $location ? $location : trim( (string) ( $summary['delivery_offer_public_label'] ?? '' ) );
			$segments[] = self::pickup_at( $location );
		} else {
			$offer      = trim( (string) ( $summary['delivery_offer_public_label'] ?? '' ) );
			$segments[] = '' !== $offer ? $offer : self::delivery();
			$locality   = trim( $locality );
			if ( '' !== $locality ) {
				$segments[] = $locality;
			}
		}

		if ( '' !== $estimate ) {
			$segments[] = $estimate;
		}

		if ( '' !== $price ) {
			$segments[] = $price;
		}

		return $segments;
	}

	/**
	 * @param array<string, string|null> $summary
	 */
	public static function selection_line( string $choice, array $summary, string $locality, string $price_text ): string {
		return implode( ' · ', self::selection_line_segments( $choice, $summary, $locality, $price_text ) );
	}

	/**
	 * Checkout confirmation groups. Does not expose IDs or internal grouping keys.
	 *
	 * @param array<string, array<string, mixed>> $contents Cart contents keyed by cart item key.
	 * @param array<string, string>               $prices   Customer-facing quoted fee per cart item key.
	 * @param string                              $cart_url Cart URL for the per-line "Change" link; '' omits the link.
	 *
	 * @return list<array{heading: string, is_pickup: bool, lines: list<array{product: string, offer: string, estimate: string, line: string, price: string, change_url: string}>}>
	 */
	public static function delivery_plan( array $contents, array $prices = [], string $cart_url = '' ): array {
		$groups = [];

		foreach ( $contents as $cart_item_key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$intent = CartDeliverySelectionSessionData::normalizeIntent(
				$item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null
			);
			if ( null === $intent ) {
				continue;
			}

			$summary = PromiseDateSurfaces::summary_for_cart_item(
				$item,
				CartDeliverySelectionSessionData::normalizeSummary(
					$item[ CartDeliverySelectionCapture::CART_SUMMARY_KEY ] ?? null
				) ?? []
			);
			$choice    = sanitize_key( (string) ( $intent['fulfilment_choice'] ?? '' ) );
			$context   = CustomerCartContext::fromCartItem( $item );
			$is_pickup = FulfilmentChoice::StorePickup->value === $choice;
			$product   = self::product_name( $item );
			$estimate  = self::compact_estimate( (string) ( $summary['estimate_text'] ?? '' ) );

			if ( $is_pickup ) {
				$heading = trim( (string) ( $summary['pickup_location_label'] ?? '' ) );
				$heading = '' !== $heading ? $heading : self::store_pickup();
				$offer   = self::store_pickup();
			} else {
				$heading = $context instanceof CustomerCartContext ? $context->publicLocalityLabel() : '';
				$heading = '' !== $heading ? $heading : self::delivery();
				$offer   = trim( (string) ( $summary['delivery_offer_public_label'] ?? '' ) );
				$offer   = '' !== $offer ? $offer : self::delivery();
			}

			$key = ( $is_pickup ? 'p:' : 'd:' ) . strtolower( $heading );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = [
					'heading'   => $heading,
					'is_pickup' => $is_pickup,
					'lines'     => [],
				];
			}

			$offer_line = $offer;
			if ( '' !== $estimate ) {
				$offer_line = $is_pickup ? $estimate : ( $offer . ' · ' . $estimate );
			}

			$price      = trim( (string) ( $prices[ (string) $cart_item_key ] ?? '' ) );
			$change_url = '' !== $cart_url && is_string( $cart_item_key ) && '' !== $cart_item_key
				? CartDeliveryUiAnchor::cart_url( $cart_url, CartDeliveryUiAnchor::for_cart_item_key( $cart_item_key ) )
				: '';

			$groups[ $key ]['lines'][] = [
				'product'    => $product,
				'offer'      => $offer,
				'estimate'   => $offer_line,
				'line'       => self::selection_line( $choice, $summary, $is_pickup ? '' : ( $heading === self::delivery() ? '' : $heading ), $price ),
				'price'      => $price,
				'change_url' => $change_url,
			];
		}

		return array_values( $groups );
	}

	public static function pickup_address( string $raw ): string {
		return PickupLocationAddressFormatter::format( $raw );
	}

	/**
	 * @param array<string, mixed> $cart_item
	 */
	private static function product_name( array $cart_item ): string {
		$data = $cart_item['data'] ?? null;
		if ( is_object( $data ) && method_exists( $data, 'get_name' ) ) {
			return trim( (string) $data->get_name() );
		}

		return '';
	}
}
