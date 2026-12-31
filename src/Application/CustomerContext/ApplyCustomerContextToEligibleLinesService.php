<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CustomerContext;

use CetechDeliveryEngine\Application\Destination\CheckoutRegionMap;
use CetechDeliveryEngine\Application\Cart\CartCustomerContextMutationService;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionSessionData;
use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionValidatorInterface;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\DeliveryAddress;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\FulfilmentAvailability;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * Transaction: copy a Delivery customer location onto compatible managed lines.
 *
 * Never converts Pickup ↔ Delivery or local ↔ International. Failed lines stay unchanged.
 */
final class ApplyCustomerContextToEligibleLinesService {

	public const REFUSED_INCOMPLETE  = 'incomplete';
	public const REFUSED_OTHER_PLACE = 'other_place';
	public const REFUSED_NOT_SERVED  = 'not_served';
	/** The typed town lies in another region than the one in the address. */
	public const REFUSED_TOWN_REGION = 'town_region';

	public function __construct(
		private CartCustomerContextMutationService $mutation,
		private ProductDeliverySelectionValidatorInterface $selection_validator,
		private LocationOfferQuoteProbe $quote_probe,
		private ?CheckoutRegionMap $regions = null
	) {
	}

	/**
	 * @param array<string, array<string, mixed>> $contents
	 *
	 * @return array{
	 *     contents: array<string, array<string, mixed>>,
	 *     updated: list<array{key: string, name: string}>,
	 *     skipped: list<array{key: string, name: string, reason: string}>
	 * }
	 */
	public function applyDeliveryLocation(
		array $contents,
		string $source_key,
		CustomerCartContext $requested
	): array {
		$updated = [];
		$skipped = [];
		$working = $contents;

		if ( ! $requested->isDelivery() ) {
			return [
				'contents' => $contents,
				'updated'  => [],
				'skipped'  => [
					[
						'key'    => $source_key,
						'name'   => $this->line_name( $contents[ $source_key ] ?? [] ),
						'reason' => __( 'Only a Delivery address can be applied to other delivery items.', 'cetech-woocommerce-delivery-engine' ),
					],
				],
			];
		}

		$location = $requested->delivery_address instanceof DeliveryAddress
			? $requested->delivery_address
			: $requested->matching_location;

		if ( ! $location instanceof DeliveryAddress && ! $location instanceof MatchingLocation ) {
			return [
				'contents' => $contents,
				'updated'  => [],
				'skipped'  => [],
			];
		}

		foreach ( array_keys( $contents ) as $key ) {
			$item = $working[ $key ] ?? null;
			if ( ! is_array( $item ) ) {
				continue;
			}

			$intent = CartDeliverySelectionSessionData::normalizeIntent(
				$item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null
			);

			if ( null === $intent ) {
				continue;
			}

			$choice        = sanitize_key( (string) ( $intent['fulfilment_choice'] ?? '' ) );
			$availability  = sanitize_key( (string) ( $intent['fulfilment_availability'] ?? '' ) );
			$source_intent = CartDeliverySelectionSessionData::normalizeIntent(
				( $contents[ $source_key ][ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null )
			);
			$source_avail  = is_array( $source_intent )
				? sanitize_key( (string) ( $source_intent['fulfilment_availability'] ?? '' ) )
				: '';

			$name = $this->line_name( $item );

			if ( FulfilmentChoice::StorePickup->value === $choice ) {
				$skipped[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item uses Store Pickup.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			if ( FulfilmentChoice::Delivery->value !== $choice ) {
				continue;
			}

			if (
				FulfilmentAvailability::InternationalFulfilment->value === $availability
				&& FulfilmentAvailability::InternationalFulfilment->value !== $source_avail
			) {
				$skipped[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item uses International Air/Sea fulfilment.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			if (
				FulfilmentAvailability::InternationalFulfilment->value !== $availability
				&& FulfilmentAvailability::InternationalFulfilment->value === $source_avail
			) {
				$skipped[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item uses local fulfilment and cannot take an international destination.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			$offer_id = isset( $intent['delivery_offer_id'] ) ? (int) $intent['delivery_offer_id'] : 0;
			$dest     = $location->toWcPackageDestination();
			$currency = ShopCurrency::of_cart( 'USD' );

			if ( $offer_id <= 0 || ! $this->quote_probe->offer_quotes_for_destination( $offer_id, $dest, $currency ) ) {
				$skipped[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item cannot be delivered to that address.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			$display_key = (string) ( $intent['display_key'] ?? '' );
			$product_id   = (int) ( $item['product_id'] ?? 0 );
			$variation_id = (int) ( $item['variation_id'] ?? 0 );
			$validated    = $this->selection_validator->validate(
				$product_id,
				$variation_id > 0 ? $variation_id : null,
				$display_key
			);

			if ( ! $validated->valid ) {
				$skipped[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'The current delivery option is no longer available for this item.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			$next = CustomerCartContext::delivery(
				$offer_id,
				$location instanceof DeliveryAddress ? $location->matching : $location,
				$location instanceof DeliveryAddress ? $location : null
			);

			$result = $this->mutation->updateWholeLine( $working, (string) $key, $next );
			if ( ! $result->ok ) {
				$skipped[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item could not be updated.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			$working   = $result->contents;
			$updated[] = [
				'key'  => $result->target_key,
				'name' => $name,
			];
		}

		return [
			'contents' => $working,
			'updated'  => $updated,
			'skipped'  => $skipped,
		];
	}

	/**
	 * Gives the address typed at checkout to every Delivery line that has no address of its own.
	 *
	 * It is used only inside the place the customer chose for the line, and only when the chosen
	 * delivery option serves it. A line that took the address before follows a later change of the
	 * form, and goes back to the chosen place when the new address does not fit.
	 *
	 * @param array<string, array<string, mixed>> $contents
	 * @param array<string, mixed>                 $checkout_address
	 *
	 * @return array{
	 *     contents: array<string, array<string, mixed>>,
	 *     changed: bool,
	 *     refused: array<string, array{name: string, reason: string, place: string, town?: string, town_region?: string, address_region?: string}>
	 * }
	 */
	public function followCheckoutAddress( array $contents, array $checkout_address ): array {
		$address  = DeliveryAddress::fromInput( $checkout_address );
		$abroad   = $this->destination_is_international( $address->matching->country_identity );
		$currency = ShopCurrency::of_cart( 'GHS' );
		$working  = $contents;
		$changed  = false;
		$refused  = [];
		$mixed_up = $address->isComplete() ? $this->town_elsewhere( $address ) : null;

		foreach ( $contents as $key => $item ) {
			$key     = (string) $key;
			$intent  = is_array( $item ) ? CartDeliverySelectionSessionData::normalizeIntent( $item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null ) : null;
			$context = is_array( $item ) ? CustomerCartContext::fromCartItem( $item ) : null;

			if ( null === $intent || ! $context instanceof CustomerCartContext || ! $context->isDelivery() || ! empty( $item[ CartDeliverySelectionCapture::CART_NEEDS_RESELECTION_KEY ] ) ) {
				continue;
			}

			$follows = is_array( $item[ CustomerCartContext::FOLLOWS_CHECKOUT_KEY ] ?? null ) ? $item[ CustomerCartContext::FOLLOWS_CHECKOUT_KEY ] : null;
			if ( null === $follows && $context->hasCompleteDeliveryAddress() ) {
				$town = $this->town_elsewhere( $context->delivery_address );
				if ( null !== $town ) {
					$refused[ $key ] = [ 'name' => $this->line_name( $item ), 'reason' => self::REFUSED_TOWN_REGION, 'place' => '' ] + $town;
				}
				continue;
			}

			$chosen   = null !== $follows ? MatchingLocation::fromArray( $follows ) : ( $context->matching_location ?? MatchingLocation::fromInput( [] ) );
			$offer_id = $context->delivery_offer_id ?? (int) ( $intent['delivery_offer_id'] ?? 0 );
			$is_abroad_service = FulfilmentAvailability::InternationalFulfilment->value === sanitize_key( (string) ( $intent['fulfilment_availability'] ?? '' ) );
			$place    = $address->isComplete() ? $chosen->narrowedTo( $this->regions?->settle( $chosen, $address->matching ) ?? $address->matching ) : null;
			$reason   = match ( true ) {
				! $address->isComplete() => self::REFUSED_INCOMPLETE,
				null !== $mixed_up => self::REFUSED_TOWN_REGION,
				! $place instanceof MatchingLocation => self::REFUSED_OTHER_PLACE,
				$this->has_store_country() && $is_abroad_service !== $abroad,
				! $this->quote_probe->offer_quotes_for_destination( $offer_id, $place->toWcPackageDestination(), $currency ) => self::REFUSED_NOT_SERVED,
				default => '',
			};

			$next = '' === $reason
				? CustomerCartContext::delivery( $offer_id, $place, $address->atLocation( $place ) )
				: CustomerCartContext::delivery( $offer_id, $chosen->isPresent() ? $chosen : null );

			// A line that never took the address and cannot take it now stays exactly as it is.
			if ( ( '' === $reason || null !== $follows ) && ! $next->equals( $context ) ) {
				$result = $this->mutation->updateWholeLine( $working, $key, $next, '' === $reason ? $chosen->toArray() : null );
				if ( $result->ok ) {
					$working = $result->contents;
					$key     = $result->target_key;
					$changed = true;
				}
			}

			if ( '' !== $reason ) {
				$refused[ $key ] = [ 'name' => $this->line_name( $item ), 'reason' => $reason, 'place' => $chosen->isPresent() ? $chosen->publicLocalityLabel() : '' ]
					+ ( self::REFUSED_TOWN_REGION === $reason ? (array) $mixed_up : [] );
			}
		}

		return [ 'contents' => $working, 'changed' => $changed, 'refused' => $refused ];
	}

	/** @return array{town: string, town_region: string, address_region: string}|null */
	private function town_elsewhere( ?DeliveryAddress $address ): ?array {
		$region = null === $address || null === $this->regions ? '' : $this->regions->town_elsewhere( $address->matching );

		return '' === $region ? null : [ 'town' => $address->matching->city, 'town_region' => $region, 'address_region' => $this->regions->region_name( $address->matching ) ];
	}

	/**
	 * Apply checkout shipping address to incomplete Delivery lines only.
	 *
	 * Never replaces a selected matching destination with a different checkout
	 * geography. Heterogeneous incomplete destinations block the bulk action.
	 *
	 * @param array<string, array<string, mixed>> $contents
	 * @param array<string, mixed>                 $checkout_address
	 *
	 * @return array{
	 *     contents: array<string, array<string, mixed>>,
	 *     updated: list<array{key: string, name: string}>,
	 *     preserved: list<array{key: string, name: string, reason: string}>,
	 *     skipped: list<array{key: string, name: string, reason: string}>,
	 *     blocked: bool
	 * }
	 */
	public function applyCheckoutAddressToIncomplete( array $contents, array $checkout_address ): array {
		$empty = [
			'contents'  => $contents,
			'updated'   => [],
			'preserved' => [],
			'skipped'   => [],
			'blocked'   => false,
		];

		$address = DeliveryAddress::fromInput( $checkout_address );
		if ( ! $address->isComplete() ) {
			$empty['skipped'][] = [
				'key'    => '',
				'name'   => '',
				'reason' => __( 'The checkout shipping address is incomplete.', 'cetech-woocommerce-delivery-engine' ),
			];

			return $empty;
		}

		if ( MatchingLocation::countDistinctPlaces( $this->incomplete_delivery_locations( $contents ) ) > 1 ) {
			return [
				'contents'  => $contents,
				'updated'   => [],
				'preserved' => $this->preservation_rows( $contents ),
				'skipped'   => [],
				'blocked'   => true,
			];
		}

		$updated   = [];
		$preserved = [];
		$skipped   = [];
		$working   = $contents;
		$checkout_is_international = $this->destination_is_international( $address->matching->country_identity );

		foreach ( array_keys( $contents ) as $key ) {
			$item = $working[ $key ] ?? null;
			if ( ! is_array( $item ) ) {
				continue;
			}

			$context = CustomerCartContext::fromCartItem( $item );
			$intent  = CartDeliverySelectionSessionData::normalizeIntent(
				$item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null
			);

			if ( null === $intent ) {
				continue;
			}

			$name       = $this->line_name( $item );
			$choice     = sanitize_key( (string) ( $intent['fulfilment_choice'] ?? '' ) );
			$availability = sanitize_key( (string) ( $intent['fulfilment_availability'] ?? '' ) );

			if ( FulfilmentChoice::StorePickup->value === $choice ) {
				$preserved[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item uses Store Pickup.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			if ( FulfilmentChoice::Delivery->value !== $choice ) {
				continue;
			}

			if ( $context instanceof CustomerCartContext && $context->hasCompleteDeliveryAddress() ) {
				$preserved[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item already has its own delivery address.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			$line_is_international = FulfilmentAvailability::InternationalFulfilment->value === $availability;
			if ( $this->has_store_country() && $line_is_international !== $checkout_is_international ) {
				$skipped[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => $line_is_international
						? __( 'This item uses International Air/Sea fulfilment.', 'cetech-woocommerce-delivery-engine' )
						: __( 'This item uses local fulfilment and cannot take an international destination.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			$line_address = $address;
			if ( $context instanceof CustomerCartContext && $context->matching_location instanceof MatchingLocation && $context->hasMatchingLocation() ) {
				if ( ! $context->matching_location->isSamePlaceAs( $address->matching ) ) {
					$preserved[] = [
						'key'    => (string) $key,
						'name'   => $name,
						'reason' => __( 'This item is going to a different destination. Add a delivery address for this item. Your selected destination will be kept.', 'cetech-woocommerce-delivery-engine' ),
					];
					continue;
				}
				// Keep the location the line was priced for, so adding the street cannot change the charge.
				$line_address = $address->atLocation( $context->matching_location );
			}

			$offer_id = isset( $intent['delivery_offer_id'] ) ? (int) $intent['delivery_offer_id'] : 0;
			$currency = ShopCurrency::of_cart( 'GHS' );

			if ( $offer_id <= 0 || ! $this->quote_probe->offer_quotes_for_destination( $offer_id, $line_address->toWcPackageDestination(), $currency ) ) {
				$skipped[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item cannot be delivered to the checkout shipping address.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			$next   = CustomerCartContext::delivery( $offer_id, $line_address->matching, $line_address );
			$result = $this->mutation->updateWholeLine( $working, (string) $key, $next );

			if ( ! $result->ok ) {
				$skipped[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item could not be updated.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			$working   = $result->contents;
			$updated[] = [
				'key'  => $result->target_key,
				'name' => $name,
			];
		}

		return [
			'contents'  => $working,
			'updated'   => $updated,
			'preserved' => $preserved,
			'skipped'   => $skipped,
			'blocked'   => false,
		];
	}

	/**
	 * Chosen locations of the Delivery lines that still need a street address.
	 *
	 * @param array<string, array<string, mixed>> $contents
	 *
	 * @return list<MatchingLocation>
	 */
	private function incomplete_delivery_locations( array $contents ): array {
		$locations = [];

		foreach ( $contents as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$intent = CartDeliverySelectionSessionData::normalizeIntent(
				$item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null
			);
			if ( null === $intent ) {
				continue;
			}

			if ( FulfilmentChoice::Delivery->value !== sanitize_key( (string) ( $intent['fulfilment_choice'] ?? '' ) ) ) {
				continue;
			}

			$context = CustomerCartContext::fromCartItem( $item );
			if ( ! $context instanceof CustomerCartContext || $context->hasCompleteDeliveryAddress() ) {
				continue;
			}

			if ( $context->matching_location instanceof MatchingLocation && $context->hasMatchingLocation() ) {
				$locations[] = $context->matching_location;
			}
		}

		return $locations;
	}

	/**
	 * @param array<string, array<string, mixed>> $contents
	 *
	 * @return list<array{key: string, name: string, reason: string}>
	 */
	private function preservation_rows( array $contents ): array {
		$rows = [];

		foreach ( $contents as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$intent = CartDeliverySelectionSessionData::normalizeIntent(
				$item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null
			);
			if ( null === $intent ) {
				continue;
			}

			$choice = sanitize_key( (string) ( $intent['fulfilment_choice'] ?? '' ) );
			$name   = $this->line_name( $item );

			if ( FulfilmentChoice::StorePickup->value === $choice ) {
				$rows[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item uses Store Pickup.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			if ( FulfilmentChoice::Delivery->value !== $choice ) {
				continue;
			}

			$context = CustomerCartContext::fromCartItem( $item );
			if ( $context instanceof CustomerCartContext && $context->hasCompleteDeliveryAddress() ) {
				$rows[] = [
					'key'    => (string) $key,
					'name'   => $name,
					'reason' => __( 'This item already has its own delivery address.', 'cetech-woocommerce-delivery-engine' ),
				];
				continue;
			}

			$rows[] = [
				'key'    => (string) $key,
				'name'   => $name,
				'reason' => __( 'This item is going to a different destination. Add a delivery address for this item. Your selected destination will be kept.', 'cetech-woocommerce-delivery-engine' ),
			];
		}

		return $rows;
	}

	private function has_store_country(): bool {
		return '' !== $this->store_country();
	}

	private function store_country(): string {
		if ( ! function_exists( 'wc_get_base_location' ) ) {
			return '';
		}

		$base = wc_get_base_location();
		if ( ! is_array( $base ) ) {
			return '';
		}

		return strtoupper( (string) ( $base['country'] ?? '' ) );
	}

	private function destination_is_international( string $country_identity ): bool {
		$store = $this->store_country();
		$dest  = strtoupper( $country_identity );

		return '' !== $store && '' !== $dest && $dest !== $store;
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private function line_name( array $item ): string {
		$data = $item['data'] ?? null;
		if ( is_object( $data ) && method_exists( $data, 'get_name' ) ) {
			$name = trim( (string) $data->get_name() );
			if ( '' !== $name ) {
				return $name;
			}
		}

		return __( 'a product in your cart', 'cetech-woocommerce-delivery-engine' );
	}
}
