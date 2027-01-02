<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CustomerContext;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\Destination\PackageDestinationZoneResolverInterface;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrder;
use CetechDeliveryEngine\Application\RateQuote\ParcelContents;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleContext;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\CanonicalResolutionContext;
use CetechDeliveryEngine\Domain\ValueObject\CurrencyCode;

/**
 * Probes whether a Delivery Option can be quoted for a matching location.
 *
 * Uses DestinationZoneMatcher geography only (country/state/city/postcode). Price rules are not
 * part of the question: an option that is closed for today still delivers to the place.
 */
final class LocationOfferQuoteProbe {

	public function __construct(
		private PackageDestinationZoneResolverInterface $zone_resolver,
		private RateQuoteEngine $quote_engine
	) {
	}

	/**
	 * @param array<string, string> $destination Matching-level WC destination.
	 */
	public function zone_ids( array $destination ): array {
		return $this->zone_resolver->resolve_zone_ids( $destination );
	}

	public function offer_quotes_for_location( int $offer_id, MatchingLocation $location, string $currency_code = '', ?ParcelContents $parcel = null ): bool {
		if ( $offer_id <= 0 || ! $location->isPresent() ) {
			return false;
		}

		$destination = $location->toWcPackageDestination();
		// A typed town counts exactly as at the checkout, so both show the same price.
		$destination['resolution_context'] = CanonicalResolutionContext::WooCommerceDestination->value;

		return $this->offer_quotes_for_destination( $offer_id, $destination, $currency_code, $parcel );
	}

	/**
	 * @param array<string, mixed> $destination
	 */
	public function offer_quotes_for_destination( int $offer_id, array $destination, string $currency_code = '', ?ParcelContents $parcel = null ): bool {
		if ( $offer_id <= 0 ) {
			return false;
		}

		if ( '' === $currency_code ) {
			$currency_code = ShopCurrency::of_cart( 'USD' );
		}

		$zone_ids = $this->zone_resolver->resolve_zone_ids( $destination );
		if ( [] === $zone_ids ) {
			return FeeAfterOrder::covers( $offer_id, $destination );
		}

		try {
			$currency = new CurrencyCode( strtoupper( $currency_code ) );
		} catch ( \InvalidArgumentException ) {
			return false;
		}

		$no_rate_card = true;

		foreach ( $zone_ids as $zone_id ) {
			$request = new RateQuoteRequest( $offer_id, $zone_id, 1, $currency, price_rules: PriceRuleContext::ignored(), contents: $parcel, country: (string) ( $destination['country'] ?? '' ) );
			$result  = $this->quote_engine->quote( $request );
			if ( $result->success && null !== $result->amount ) {
				return true;
			}

			// The charge depends on the product, and nobody asked about one. The product page and the cart do.
			if ( RateQuoteEngine::ERROR_PRODUCT_NEEDED === $result->error_code ) {
				return true;
			}

			if ( RateQuoteEngine::ERROR_NO_MATCHING_RATE_CARD !== $result->error_code ) {
				$no_rate_card = false;
			}
		}

		return $no_rate_card && FeeAfterOrder::covers( $offer_id, $destination );
	}
}
