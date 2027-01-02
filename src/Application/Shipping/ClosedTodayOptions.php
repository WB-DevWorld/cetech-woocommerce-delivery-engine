<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipping;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionSessionData;
use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleCartState;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleContext;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/** Whether today is over for the Delivery Option of a cart line, so that it arrives on a later day. */
final class ClosedTodayOptions {

	public function __construct( private SelectedOfferShippingRateCalculator $calculator, private PriceRuleCartState $state ) {
	}

	/**
	 * @param array<string, mixed>       $cart_item
	 * @param ProductDeliveryOption|null $alternative Another option for the same line. Null: the chosen one.
	 *
	 * @return bool|null Null when no charge can close, or when the option has no price for the place of the line.
	 */
	public function includes( array $cart_item, ?ProductDeliveryOption $alternative = null ): ?bool {
		$intent = CartDeliverySelectionSessionData::normalizeIntent( $cart_item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null );

		if ( null === $intent || ! $this->state->can_close() ) {
			return null;
		}

		$destination = CustomerCartContext::fromCartItem( $cart_item )?->toWcPackageDestination() ?? [];

		if ( '' === trim( (string) ( $destination['country'] ?? '' ) ) ) {
			$customer    = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->customer ?? null ) : null;
			$destination = $customer instanceof \WC_Customer
				? [ 'country' => $customer->get_shipping_country(), 'state' => $customer->get_shipping_state(), 'city' => $customer->get_shipping_city(), 'postcode' => $customer->get_shipping_postcode() ]
				: [];
		}

		if ( null !== $alternative ) {
			$intent['delivery_offer_id']       = $alternative->delivery_offer_id;
			$intent['fulfilment_choice']       = FulfilmentChoice::Delivery->value;
			$intent['fulfilment_availability'] = $alternative->fulfilment_availability;
		}

		$quote = $this->calculator->quote_for_selection( $cart_item, $intent, $destination, ShopCurrency::of_cart(), PriceRuleContext::while_shopping( null )->with_closed_options() );

		return $quote->success ? $quote->closed_today : null;
	}
}
