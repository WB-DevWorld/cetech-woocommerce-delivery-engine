<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Checkout;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\CustomerContext\CustomerFacingDeliveryPrice;
use CetechDeliveryEngine\Application\RateQuote\OrderGoodsAmount;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleCartState;
use CetechDeliveryEngine\Application\Shipping\DeliveryGroupIdentity;
use CetechDeliveryEngine\Application\Shipping\SelectedOfferShippingRateCalculator;
use CetechDeliveryEngine\Application\Shipping\SelectedOfferShippingRateResult;

/**
 * Tells the customer why a chosen delivery option has no price: its order-by time has passed, it
 * cannot arrive today, or the order is below its minimum.
 *
 * An error notice from the first hook stops the order on the cart page and Classic checkout. The
 * Store API reports its own cart errors before it runs that hook, so Blocks gets the message there.
 */
final class PriceRuleNotices {

	public function __construct(
		private PriceRuleCartState $state,
		private SelectedOfferShippingRateCalculator $calculator
	) {
	}

	public function register(): void {
		if ( $this->calculator->is_runtime_active() ) {
			add_action( 'woocommerce_check_cart_items', [ $this, 'add_notices' ], 20, 0 );
			// After BlocksCheckoutValidation, whose "no delivery price" message says less.
			add_action( 'woocommerce_store_api_cart_errors', [ $this, 'add_store_api_errors' ], 20, 1 );
		}
	}

	public function add_notices(): void {
		foreach ( $this->messages() as $message ) {
			if ( ! wc_has_notice( $message, 'error' ) ) {
				wc_add_notice( $message, 'error' );
			}
		}
	}

	public function add_store_api_errors( mixed $errors ): void {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}

		$messages = $this->messages();

		if ( [] !== $messages ) {
			// Replaced, not added: the cart shows the last message of a code, placing the order the first.
			$errors->remove( 'cetech_de_delivery_selection' );
			$errors->add( 'cetech_de_delivery_selection', implode( ' ', $messages ) );
		}
	}

	/** @return list<string> */
	public function messages(): array {
		$cart = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->cart ?? null ) : null;

		if ( ! is_object( $cart ) || ! $this->state->has_rules() ) {
			return [];
		}

		$messages = [];

		foreach ( $cart->get_shipping_packages() as $package ) {
			if ( ! is_array( $package ) || ! DeliveryGroupIdentity::is_managed_package( $package ) ) {
				continue;
			}

			$option  = trim( (string) ( DeliveryGroupIdentity::package_meta( $package )['offer_public_label'] ?? '' ) );
			$message = $this->message(
				'' !== $option ? $option : __( 'Delivery', 'cetech-woocommerce-delivery-engine' ),
				$this->calculator->calculate_for_package( $package )
			);

			if ( null !== $message ) {
				$messages[] = $message;
			}
		}

		return array_values( array_unique( $messages ) );
	}

	private function message( string $option, SelectedOfferShippingRateResult $result ): ?string {
		if ( SelectedOfferShippingRateCalculator::BLOCK_ORDER_BY_PASSED === $result->block_reason ) {
			return sprintf(
				/* translators: 1: delivery option, 2: time of day */
				__( '“%1$s” is only for orders placed before %2$s. Please choose another delivery option in your cart.', 'cetech-woocommerce-delivery-engine' ),
				$option,
				$this->time( (string) $result->price_rules?->order_by_time )
			);
		}

		if ( SelectedOfferShippingRateCalculator::BLOCK_NOT_SAME_DAY === $result->block_reason ) {
			/* translators: %s: delivery option */
			return sprintf( __( '“%s” is not available today. Please choose another delivery option in your cart.', 'cetech-woocommerce-delivery-engine' ), $option );
		}

		if ( SelectedOfferShippingRateCalculator::BLOCK_BELOW_MINIMUM_ORDER === $result->block_reason ) {
			$minimum  = (string) $result->price_rules?->minimum_amount;
			$currency = ShopCurrency::of_cart();

			return sprintf(
				/* translators: 1: delivery option, 2: minimum order amount, 3: amount still missing */
				__( '“%1$s” needs an order of at least %2$s. Add %3$s more, or choose another delivery option in your cart.', 'cetech-woocommerce-delivery-engine' ),
				$option,
				CustomerFacingDeliveryPrice::format_amount( $minimum, $currency ),
				CustomerFacingDeliveryPrice::format_amount( number_format( (float) $minimum - (float) OrderGoodsAmount::in_cart(), 4, '.', '' ), $currency )
			);
		}

		return null;
	}

	/** In the shop's own time format, such as "3:00 pm". */
	private function time( string $time ): string {
		return (string) wp_date( (string) get_option( 'time_format', 'H:i' ), strtotime( '2026-01-01 ' . $time . ' UTC' ), new \DateTimeZone( 'UTC' ) );
	}
}
