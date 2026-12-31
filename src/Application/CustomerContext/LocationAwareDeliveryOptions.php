<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CustomerContext;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Application\Selector\CustomerVisibleDeliveryOptionGate;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * Filters product delivery options for a customer matching location.
 *
 * Pickup does not require a delivery destination. Delivery options require a
 * matching location and an authoritative DE quote for that geography, product
 * and quantity. Unquoted delivery options fail closed and are omitted.
 */
final class LocationAwareDeliveryOptions {

	public function __construct(
		private LocationOfferQuoteProbe $quote_probe,
		private ?ProductPageDeliveryPriceQuote $price_quote = null,
		private ?ShopperDeliveryLocationPrecision $precision = null
	) {
	}

	/**
	 * @param list<ProductDeliveryOption> $options
	 * @param bool                        $whole_place False for an item already in the basket: it keeps its price,
	 *                                                 also when it was added before areas were asked for.
	 *
	 * @return list<ProductDeliveryOption>
	 */
	public function filter(
		array $options,
		?MatchingLocation $location,
		string $currency_code = '',
		?ProductPageQuoteContext $quote_context = null,
		bool $whole_place = true
	): array {
		if ( '' === $currency_code ) {
			$currency_code = ShopCurrency::of_cart( 'USD' );
		}

		$filtered = [];
		$unpriced = [];

		foreach ( $options as $option ) {
			if ( FulfilmentChoice::StorePickup->value === $option->fulfilment_choice ) {
				if ( $option->is_available && $this->price_quote instanceof ProductPageDeliveryPriceQuote && $quote_context instanceof ProductPageQuoteContext ) {
					$price = $this->price_quote->price_for_option( $option, $quote_context, $location, $currency_code );
					$filtered[] = $price instanceof CustomerFacingDeliveryPrice ? $option->withCustomerPrice( $price ) : $option;
					continue;
				}

				$filtered[] = $option;
				continue;
			}

			if ( ! $option->is_available ) {
				continue;
			}

			if ( ! $location instanceof MatchingLocation || ! $location->isPresent() ) {
				continue;
			}

			if ( $this->precision instanceof ShopperDeliveryLocationPrecision ) {
				$precision = $whole_place ? $this->precision->evaluate( $location ) : $this->precision->evaluate_price( $location );
				if ( ! $precision->sufficient ) {
					continue;
				}
			}

			$offer_id = $option->delivery_offer_id;
			if ( ! is_int( $offer_id ) || $offer_id <= 0 ) {
				continue;
			}

			if ( $this->price_quote instanceof ProductPageDeliveryPriceQuote && $quote_context instanceof ProductPageQuoteContext ) {
				$price = $this->price_quote->price_for_option( $option, $quote_context, $location, $currency_code );
				if ( ! $price instanceof CustomerFacingDeliveryPrice ) {
					$unpriced[] = $option;
					continue;
				}
				$priced = $option->withCustomerPrice( $price );
				if ( ! CustomerVisibleDeliveryOptionGate::is_selectable_pdp_card( $priced ) ) {
					continue;
				}
				$filtered[] = $priced;
				continue;
			}

			if ( $this->quote_probe->offer_quotes_for_location( $offer_id, $location, $currency_code ) ) {
				if ( ! CustomerVisibleDeliveryOptionGate::is_selectable_pdp_card( $option ) ) {
					continue;
				}
				$filtered[] = $option;
			}
		}

		$delivers = array_filter( $filtered, static fn ( ProductDeliveryOption $option ): bool => FulfilmentChoice::StorePickup->value !== $option->fulfilment_choice );

		return [] === $delivers && [] !== $unpriced && $location instanceof MatchingLocation && $quote_context instanceof ProductPageQuoteContext
			? [ ...$this->closed_today( $unpriced, $quote_context, $location, $currency_code ), ...$filtered ]
			: array_values( $filtered );
	}

	/**
	 * An order can always be placed: when the time or the day has closed every Delivery Option of the
	 * product, they stay on offer for a later day instead of leaving none.
	 *
	 * @param list<ProductDeliveryOption> $options
	 *
	 * @return list<ProductDeliveryOption>
	 */
	private function closed_today( array $options, ProductPageQuoteContext $context, MatchingLocation $location, string $currency_code ): array {
		$kept = [];

		foreach ( $options as $option ) {
			$price = $this->price_quote?->price_for_option( $option, $context, $location, $currency_code, true );

			if ( ! $price instanceof CustomerFacingDeliveryPrice ) {
				continue;
			}

			$option = $option->withCustomerPrice( $price );
			// Its own estimate, such as "Today", no longer holds. A promised date already names the right day.
			$option = PromiseDateSurfaces::is_promise_text( (string) $option->estimate_text ) ? $option : $option->withPromiseEstimate( PromiseDateSurfaces::next_delivery_day(), true );

			if ( CustomerVisibleDeliveryOptionGate::is_selectable_pdp_card( $option ) ) {
				$kept[] = $option;
			}
		}

		return $kept;
	}

	public function delivery_requires_matching_location( array $options ): bool {
		foreach ( $options as $option ) {
			if ( $option instanceof ProductDeliveryOption && FulfilmentChoice::Delivery->value === $option->fulfilment_choice && $option->is_available ) {
				return true;
			}
		}

		return false;
	}
}
