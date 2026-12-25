<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\SearchData;

use CetechDeliveryEngine\Application\RateQuote\PriceRuleContext;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteResult;
use CetechDeliveryEngine\Application\Selector\CustomerVisibleDeliveryOptionGate;
use CetechDeliveryEngine\Application\Selector\DeliveryEstimateFormatter;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionValidatorInterface;
use CetechDeliveryEngine\Application\Shipping\SelectedOfferShippingRateCalculator;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * The delivery terms of one product that may be published to everyone, per country.
 *
 * A search engine shows one price to people who have not said where they live or when they order.
 * So a country is listed only when every address in it has a delivery option with a price and a
 * number of days, and the terms are those of the cheapest option of the dearest area. Prices come
 * from RateQuoteEngine, as in the cart. Whatever cannot be promised to all of them is left out.
 */
final class ProductDeliveryTerms {

	private const MAX_COUNTRIES = 10;

	/** @param \Closure(int, int): list<ProductDeliveryOption> $options What the shop offers for a product and variation. */
	public function __construct(
		private \Closure $options,
		private ProductDeliverySelectionValidatorInterface $validator,
		private DeliveryOfferRepositoryInterface $offers,
		private SelectedOfferShippingRateCalculator $calculator,
		private RateQuoteEngine $quotes,
		private CountryDeliveryAreas $areas
	) {
	}

	/** Do shoppers of this shop pay the plugin's delivery prices at all? */
	public function apply(): bool {
		return $this->calculator->is_runtime_active();
	}

	/**
	 * @param string       $item_price   One piece as the cart counts it, for free delivery and minimum order.
	 * @param list<string> $countries    Countries the shop delivers to.
	 * @param string       $home         The shop's own country. Only this one can rest on "Everywhere else", which names no country.
	 *
	 * @return list<CountryDeliveryTerms>|null Null when the product can only be collected. Empty when nothing is certain.
	 */
	public function for_product( int $product_id, int $variation_id, string $item_price, string $currency, array $countries, string $home, \DateTimeZone $zone ): ?array {
		$offered = ( $this->options )( $product_id, $variation_id );
		$options = array_filter(
			$offered,
			static fn ( ProductDeliveryOption $option ): bool => FulfilmentChoice::Delivery->value === $option->fulfilment_choice && $option->is_available
		);

		if ( [] === $options ) {
			// Nothing at all means the plugin does not sell this product, or checkout is paused.
			return [] === $offered ? [] : null;
		}

		$countries = array_intersect( array_unique( [ $home, ...$this->areas->countries() ] ), $countries );
		$countries = array_slice( array_values( $countries ), 0, self::MAX_COUNTRIES );
		$area_ids  = [] === $countries ? [] : array_values( array_unique( array_merge( ...array_map( $this->areas->serving( ... ), $countries ) ) ) );
		$cheapest  = [];

		foreach ( $options as $option ) {
			foreach ( $this->terms_by_area( $option, $product_id, $variation_id, $item_price, $currency, $area_ids, $zone ) as $area_id => $terms ) {
				if ( ! isset( $cheapest[ $area_id ] ) || (float) $terms['amount'] < (float) $cheapest[ $area_id ]['amount'] ) {
					$cheapest[ $area_id ] = $terms;
				}
			}
		}

		$found = [];

		foreach ( $countries as $country ) {
			$terms = $this->for_country( $country, $cheapest );

			if ( null !== $terms ) {
				$found[] = $terms;
			}
		}

		return $found;
	}

	/** @param array<int, array{amount: string, days: DeliveryDays}> $cheapest */
	private function for_country( string $country, array $cheapest ): ?CountryDeliveryTerms {
		$area_ids = array_values( array_intersect( $this->areas->serving( $country ), array_keys( $cheapest ) ) );

		if ( [] === $area_ids || ! $this->areas->cover_country( $country, $area_ids ) ) {
			return null;
		}

		// An area ranked below one that takes the whole country never sets a price.
		$reached = PHP_INT_MAX;

		foreach ( $area_ids as $area_id ) {
			if ( $this->areas->cover_country( $country, [ $area_id ] ) ) {
				$reached = min( $reached, $this->areas->priority( $area_id ) );
			}
		}

		$amounts = [];
		$days    = null;

		foreach ( $area_ids as $area_id ) {
			if ( $this->areas->priority( $area_id ) > $reached ) {
				continue;
			}

			$amounts[] = (float) $cheapest[ $area_id ]['amount'];
			$days      = null === $days ? $cheapest[ $area_id ]['days'] : $days->widened_by( $cheapest[ $area_id ]['days'] );
		}

		if ( null === $days ) {
			return null;
		}

		return new CountryDeliveryTerms( $country, number_format( max( $amounts ), 4, '.', '' ), max( $amounts ) === min( $amounts ), $days );
	}

	/**
	 * @param list<int> $area_ids
	 *
	 * @return array<int, array{amount: string, days: DeliveryDays}> Empty when the option cannot be described for everyone.
	 */
	private function terms_by_area( ProductDeliveryOption $option, int $product_id, int $variation_id, string $item_price, string $currency, array $area_ids, \DateTimeZone $zone ): array {
		$days = $this->days_shown( $option );

		if ( null === $days ) {
			return [];
		}

		$choice = $this->validator->validate( $product_id, $variation_id > 0 ? $variation_id : null, $option->display_key );

		if ( ! $choice->valid || ! is_array( $choice->intent ) ) {
			return [];
		}

		$request = $this->calculator->build_quote_request( [ 'product_id' => $product_id, 'variation_id' => $variation_id, 'quantity' => 1 ], $choice->intent, $area_ids[0] ?? 0, $currency );

		if ( null === $request ) {
			return [];
		}

		$terms = [];

		foreach ( $area_ids as $area_id ) {
			$quote = fn ( string $time ): RateQuoteResult => $this->quotes->quote( self::request_for( $request, $area_id, PriceRuleContext::on_any_day( $item_price, new \DateTimeImmutable( 'today ' . $time, $zone ) ) ) );
			$early = $quote( '00:00' );

			if ( RateQuoteEngine::ERROR_NO_MATCHING_RATE_CARD === $early->error_code ) {
				continue;
			}

			// One piece is below the minimum order, or the charge has a fault. Checkout then refuses the
			// option here instead of trying a wider area, so its price elsewhere says nothing either.
			if ( ! $early->success || null === $early->amount ) {
				return [];
			}

			$amount    = $early->amount->amount();
			$area_days = $days;

			// The page may be read at any hour: take the dearer of the first and the last minute of a day.
			if ( [] !== ( $early->price_rules?->times() ?? [] ) ) {
				$late = $quote( '23:59' );

				if ( $late->success && null !== $late->amount ) {
					$amount = (float) $late->amount->amount() > (float) $amount ? $late->amount->amount() : $amount;
				} elseif ( RateQuoteEngine::ERROR_ORDER_BY_PASSED === $late->error_code ) {
					$area_days = $days->or_a_day_later();
				} else {
					return [];
				}
			}

			// The page may also be read on a day without delivery, when this option is closed.
			if ( null !== $early->price_rules?->same_day_only ) {
				$area_days = $days->or_a_day_later();
			}

			$terms[ $area_id ] = [ 'amount' => $amount, 'days' => $area_days ];
		}

		return $terms;
	}

	/** Only the days that the product page shows. An estimate that staff typed as text is never guessed at. */
	private function days_shown( ProductDeliveryOption $option ): ?DeliveryDays {
		if ( ! CustomerVisibleDeliveryOptionGate::is_selectable_pdp_card( $option ) || null === $option->delivery_offer_id ) {
			return null;
		}

		$offer = $this->offers->findById( $option->delivery_offer_id );

		return null !== $offer && DeliveryEstimateFormatter::from_offer( $offer ) === $option->estimate_text ? DeliveryDays::from_offer( $offer ) : null;
	}

	/** The same question for another area. What the price depends on besides that is read only once per option. */
	private static function request_for( RateQuoteRequest $request, int $area_id, PriceRuleContext $price_rules ): RateQuoteRequest {
		return new RateQuoteRequest( ...array_merge( get_object_vars( $request ), [ 'destination_zone_id' => $area_id, 'price_rules' => $price_rules ] ) );
	}
}
