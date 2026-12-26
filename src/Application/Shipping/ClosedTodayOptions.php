<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipping;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionSessionData;
use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleCartState;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleContext;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;

/** Whether today is over for the Delivery Option of a cart line, so that it arrives on a later day. */
final class ClosedTodayOptions {

	public function __construct( private SelectedOfferShippingRateCalculator $calculator, private PriceRuleCartState $state ) {
	}

	/**
	 * @param array<string, mixed> $cart_item
	 * @param int|null             $delivery_offer_id Another option for the same line. Null: the chosen one.
	 */
	public function includes( array $cart_item, ?int $delivery_offer_id = null ): bool {
		$intent = CartDeliverySelectionSessionData::normalizeIntent( $cart_item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null );

		if ( null === $intent || ! $this->state->can_close() ) {
			return false;
		}

		$destination = CustomerCartContext::fromCartItem( $cart_item )?->toWcPackageDestination() ?? [];

		if ( '' === trim( (string) ( $destination['country'] ?? '' ) ) ) {
			$customer    = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->customer ?? null ) : null;
			$destination = $customer instanceof \WC_Customer
				? [ 'country' => $customer->get_shipping_country(), 'state' => $customer->get_shipping_state(), 'city' => $customer->get_shipping_city(), 'postcode' => $customer->get_shipping_postcode() ]
				: [];
		}

		if ( null !== $delivery_offer_id ) {
			$intent['delivery_offer_id'] = $delivery_offer_id;
		}

		return $this->calculator->quote_for_selection( $cart_item, $intent, $destination, ShopCurrency::of_cart(), PriceRuleContext::while_shopping( null )->with_closed_options() )->closed_today;
	}
}
