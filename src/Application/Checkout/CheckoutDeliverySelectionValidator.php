<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Checkout;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyControlRuntime;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyControlResponse;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionFingerprint;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionRevalidationResult;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionRevalidator;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionSessionData;
use CetechDeliveryEngine\Application\CustomerContext\LocationOfferQuoteProbe;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Application\RateQuote\ParcelContents;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use WP_Error;

/**
 * Checkout preflight validation for captured cart delivery selections.
 *
 * Does not calculate shipping, alter totals, write order meta, or mutate cart.
 */
final class CheckoutDeliverySelectionValidator {

	public function __construct(
		private FeatureFlags $feature_flags,
		private Requirements $requirements,
		private CartDeliverySelectionCapture $cart_capture,
		private CartDeliverySelectionRevalidator $cart_revalidator,
		private ?LocationOfferQuoteProbe $quote_probe = null,
		private ?EmergencyControlRuntime $emergency_control = null,
		private ?CheckoutAddressFollower $address_follower = null
	) {
	}

	public function register(): void {
		if ( ! $this->is_active() ) {
			return;
		}

		add_action( 'woocommerce_after_checkout_validation', [ $this, 'validate_checkout' ], 10, 2 );
	}

	public function is_active(): bool {
		return $this->feature_flags->is_enabled( 'enable_checkout_delivery_selection_validation' )
			&& $this->feature_flags->is_enabled( 'enable_cart_delivery_selection_capture' )
			&& $this->feature_flags->is_enabled( 'enable_product_delivery_selector' )
			&& $this->requirements->is_woocommerce_active();
	}

	public function is_flag_enabled(): bool {
		return $this->feature_flags->is_enabled( 'enable_checkout_delivery_selection_validation' );
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function validate_checkout( array $data, WP_Error $errors ): void {
		unset( $data );

		if ( ! $this->is_active() ) {
			return;
		}

		$result = $this->validate_cart();

		if ( $result->valid ) {
			return;
		}

		foreach ( array_unique( $result->messages ) as $message ) {
			$errors->add( 'cetech_de_delivery_selection', $message );
		}
	}

	/**
	 * @param bool $placing_order False while the customer is still shopping or typing: a delivery
	 *                            address that is not there yet is then no error.
	 */
	public function validate_cart( bool $placing_order = true ): CheckoutDeliveryValidationResult {
		$decision = $this->emergency_control?->cart_decision();
		if ( null !== $decision && ! $decision->allowed ) { return CheckoutDeliveryValidationResult::invalid( [ EmergencyControlResponse::shopper_message( $decision ) ] ); }
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return CheckoutDeliveryValidationResult::valid();
		}

		$messages              = [];
		$affected_keys           = [];
		$status_counts           = [];
		$customer_message_shown  = false;

		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			if ( ! is_array( $cart_item ) ) {
				continue;
			}

			$key = (string) $cart_item_key;
			$line_result = $this->validate_cart_line( $key, $cart_item, $placing_order );

			if ( null === $line_result ) {
				continue;
			}

			$status = $line_result['status'];
			$status_counts[ $status ] = ( $status_counts[ $status ] ?? 0 ) + 1;

			if ( CartDeliverySelectionRevalidationResult::STATUS_VALID === $status ) {
				continue;
			}

			$affected_keys[] = $key;
			$message          = $line_result['message'] ?? $this->checkout_error_message( $status, $cart_item );

			if ( '' !== $message && ( ! $customer_message_shown || isset( $line_result['message'] ) ) ) {
				$messages[] = $message;
				if ( ! isset( $line_result['message'] ) ) {
					$customer_message_shown = true;
				}
			} elseif ( ! $customer_message_shown ) {
				$messages[]             = $this->checkout_error_message( $status, $cart_item );
				$customer_message_shown = true;
			}
		}

		if ( [] === $affected_keys ) {
			return CheckoutDeliveryValidationResult::valid( [], [], $status_counts );
		}

		return CheckoutDeliveryValidationResult::invalid( $messages, $affected_keys, $status_counts );
	}

	/**
	 * @param array<string, mixed> $cart_item
	 *
	 * @return array{status: string, message?: string}|null Null when line is out of checkout validation scope.
	 */
	private function validate_cart_line( string $cart_item_key, array $cart_item, bool $placing_order ): ?array {
		$product_id   = (int) ( $cart_item['product_id'] ?? 0 );
		$variation_id = (int) ( $cart_item['variation_id'] ?? 0 );

		if ( $product_id <= 0 ) {
			return null;
		}

		$has_selection = isset( $cart_item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] );

		if ( $has_selection ) {
			if ( $this->has_hash_mismatch( $cart_item ) ) {
				return $this->failed_choice( CartDeliverySelectionRevalidationResult::STATUS_INVALID, $cart_item );
			}

			$revalidation = $this->cart_revalidator->revalidate_cart_item( $cart_item_key, $cart_item );

			if ( CartDeliverySelectionRevalidationResult::STATUS_VALID !== $revalidation->status ) {
				// A closed or fully booked pickup location says so instead of "options have changed".
				if ( CartDeliverySelectionRevalidationResult::STATUS_UNAVAILABLE === $revalidation->status && PickupScheduleSurfaces::active() && null !== PickupScheduleSurfaces::unavailable_for_cart_item( $cart_item, [] ) ) {
					return [ 'status' => $revalidation->status, 'message' => $revalidation->message ];
				}

				return $this->failed_choice( $revalidation->status, $cart_item );
			}

			$context_result = $this->validate_customer_context( $cart_item, $cart_item_key, $placing_order );
			if ( null !== $context_result ) {
				return $context_result;
			}

			return [ 'status' => CartDeliverySelectionRevalidationResult::STATUS_VALID ];
		}

		if ( ! $this->cart_capture->should_apply_capture_to_line( $product_id, $variation_id ) ) {
			return null;
		}

		$assessment = $this->cart_capture->assess_product_selection( $product_id, $variation_id );

		if ( 'none' === $assessment['requirement'] ) {
			return null;
		}

		if ( 'blocked' === $assessment['requirement'] ) {
			return $this->failed_choice( CartDeliverySelectionRevalidationResult::STATUS_UNAVAILABLE, $cart_item );
		}

		return [ 'status' => CartDeliverySelectionRevalidationResult::STATUS_MISSING ];
	}

	/**
	 * "Choose again" is the default text for a failed line; a product with no option left says so.
	 *
	 * @param array<string, mixed> $cart_item
	 *
	 * @return array{status: string, message?: string}
	 */
	private function failed_choice( string $status, array $cart_item ): array {
		$message = $this->cart_capture->undeliverable_message( $cart_item );

		return null === $message ? [ 'status' => $status ] : [ 'status' => $status, 'message' => $message ];
	}

	/**
	 * Fail closed for Classic per-item context. v1 lines without CustomerCartContext
	 * keep existing selection-only validation (Blocks non-regression).
	 *
	 * @param array<string, mixed> $cart_item
	 *
	 * @return array{status: string, message: string}|null
	 */
	private function validate_customer_context( array $cart_item, string $cart_item_key = '', bool $placing_order = true ): ?array {
		$context = CustomerCartContext::fromCartItem( $cart_item );
		if ( ! $context instanceof CustomerCartContext ) {
			return null;
		}

		$name = $this->line_name( $cart_item );

		if ( $context->isPickup() ) {
			if ( ! $context->isPickupComplete() ) {
				return [
					'status'  => CartDeliverySelectionRevalidationResult::STATUS_INVALID,
					'message' => '' !== $name
						? sprintf(
							/* translators: %s: product name */
							__( '“%s” needs a pickup location before you can place this order.', 'cetech-woocommerce-delivery-engine' ),
							$name
						)
						: __( 'Please choose a pickup location before placing this order.', 'cetech-woocommerce-delivery-engine' ),
				];
			}

			return null;
		}

		if ( FulfilmentChoice::Delivery->value !== $context->fulfilment_choice ) {
			return null;
		}

		if ( ! $placing_order && ! $context->hasCompleteDeliveryAddress() ) {
			return null;
		}

		$explanation = $placing_order ? $this->address_follower?->explain( $cart_item_key ) : null;
		if ( null !== $explanation ) {
			return [ 'status' => CartDeliverySelectionRevalidationResult::STATUS_INVALID, 'message' => $explanation ];
		}

		if ( ! $context->hasMatchingLocation() ) {
			return [
				'status'  => CartDeliverySelectionRevalidationResult::STATUS_INVALID,
				'message' => '' !== $name
					? sprintf(
						/* translators: %s: product name */
						__( '“%s” needs a delivery location before you can place this order.', 'cetech-woocommerce-delivery-engine' ),
						$name
					)
					: __( 'Please enter a delivery location before placing this order.', 'cetech-woocommerce-delivery-engine' ),
			];
		}

		if ( ! $context->hasCompleteDeliveryAddress() ) {
			return [
				'status'  => CartDeliverySelectionRevalidationResult::STATUS_INVALID,
				'message' => '' !== $name
					? sprintf(
						/* translators: %s: product name */
						__( '“%s” needs a complete delivery address before you can place this order.', 'cetech-woocommerce-delivery-engine' ),
						$name
					)
					: __( 'Complete the delivery address before placing your order.', 'cetech-woocommerce-delivery-engine' ),
			];
		}

		$offer_id = $context->delivery_offer_id ?? 0;
		$currency = ShopCurrency::of_cart( 'GHS' );
		if (
			$this->quote_probe instanceof LocationOfferQuoteProbe
			&& $offer_id > 0
			&& ! $this->quote_probe->offer_quotes_for_destination( $offer_id, $context->toWcPackageDestination(), $currency, ParcelContents::of_cart_items( [ $cart_item ] ) )
		) {
			return [
				'status'  => CartDeliverySelectionRevalidationResult::STATUS_INVALID,
				'message' => '' !== $name
					? sprintf(
						/* translators: %s: product name */
						__( 'Delivery is not available to the selected address for “%s”.', 'cetech-woocommerce-delivery-engine' ),
						$name
					)
					: __( 'Delivery is not available to one of the selected addresses.', 'cetech-woocommerce-delivery-engine' ),
			];
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $cart_item
	 */
	private function line_name( array $cart_item ): string {
		$data = $cart_item['data'] ?? null;
		if ( is_object( $data ) && method_exists( $data, 'get_name' ) ) {
			$name = trim( (string) $data->get_name() );
			if ( '' !== $name ) {
				return $name;
			}
		}

		return '';
	}

	/**
	 * @param array<string, mixed> $cart_item
	 */
	private function has_hash_mismatch( array $cart_item ): bool {
		$intent_raw = $cart_item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null;
		$hash_raw   = $cart_item[ CartDeliverySelectionCapture::CART_HASH_KEY ] ?? null;

		if ( null === $intent_raw || null === $hash_raw ) {
			return false;
		}

		$intent = CartDeliverySelectionSessionData::normalizeIntent( $intent_raw );
		$hash   = CartDeliverySelectionSessionData::normalizeHash( $hash_raw );

		if ( null === $intent || null === $hash ) {
			return true;
		}

		return ! hash_equals( CartDeliverySelectionFingerprint::fromIntent( $intent ), $hash );
	}

	/**
	 * @param array<string, mixed> $cart_item
	 */
	private function checkout_error_message( string $status, array $cart_item = [] ): string {
		if ( CartDeliverySelectionRevalidationResult::STATUS_MISSING === $status ) {
			return __(
				'Please select a delivery option for all products in your cart before checking out.',
				'cetech-woocommerce-delivery-engine'
			);
		}

		$name = '';
		$data = $cart_item['data'] ?? null;

		if ( is_object( $data ) && method_exists( $data, 'get_name' ) ) {
			$name = trim( (string) $data->get_name() );
		}

		if ( '' === $name && function_exists( 'wc_get_product' ) ) {
			$product_id = (int) ( $cart_item['product_id'] ?? 0 );
			$product    = $product_id > 0 ? wc_get_product( $product_id ) : false;

			if ( is_object( $product ) && method_exists( $product, 'get_name' ) ) {
				$name = trim( (string) $product->get_name() );
			}
		}

		if ( '' !== $name ) {
			return sprintf(
				/* translators: %s: product name */
				__( 'Delivery options for “%s” have changed. Please return to your cart and choose a delivery option. You do not need to remove the product.', 'cetech-woocommerce-delivery-engine' ),
				$name
			);
		}

		return __(
			'Delivery options for an item in your cart have changed. Please return to your cart and choose a delivery option. You do not need to remove the product.',
			'cetech-woocommerce-delivery-engine'
		);
	}
}
