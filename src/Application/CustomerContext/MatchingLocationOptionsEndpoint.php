<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CustomerContext;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyControlResponse;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyControlRuntime;

use CetechDeliveryEngine\Application\Selector\ProductDeliveryFulfilmentCapabilities;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOptionsBuilder;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\CustomerContext\ShopperLocationPrecision;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Application\Cart\BasketPlace;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Presentation\Shared\DeliveryPresentationLabels;
use CetechDeliveryEngine\Support\ProductVisibility;
use CetechDeliveryEngine\Support\StorefrontOptionsBudget;
use CetechDeliveryEngine\Support\StorefrontRequestCheck;

/**
 * AJAX: resolve delivery options for a PDP matching location.
 */
final class MatchingLocationOptionsEndpoint {

	public const ACTION = 'cetech_de_matching_location_options';

	public function __construct(
		private FeatureFlags $feature_flags,
		private Requirements $requirements,
		private CartDeliverySelectionCapture $cart_capture,
		private LocationAwareDeliveryOptions $location_options,
		private CustomerBrowsingLocationStore $browsing_store,
		private ?ShopperDeliveryLocationPrecision $precision = null,
		private ?EmergencyControlRuntime $emergency_control = null
	) {
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, [ $this, 'handle' ] );
	}

	public function handle(): void {
		$nonce = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['nonce'] ) ) : '';

		if ( ! StorefrontRequestCheck::passes( $nonce, self::ACTION ) ) {
			wp_send_json_error( [ 'message' => __( 'Delivery options are temporarily unavailable. Please try again.', 'cetech-woocommerce-delivery-engine' ) ], 400 );
		}
		StorefrontOptionsBudget::enforce();

		$product_id   = isset( $_REQUEST['product_id'] ) ? absint( wp_unslash( (string) $_REQUEST['product_id'] ) ) : 0;
		$variation_id = isset( $_REQUEST['variation_id'] ) ? absint( wp_unslash( (string) $_REQUEST['variation_id'] ) ) : 0;
		$quantity     = isset( $_REQUEST['quantity'] ) ? (int) wp_unslash( (string) $_REQUEST['quantity'] ) : 1;
		$location     = MatchingLocation::fromInput(
			[
				'country'                 => isset( $_REQUEST['country'] ) ? wp_unslash( (string) $_REQUEST['country'] ) : '',
				'state'                   => isset( $_REQUEST['state'] ) ? wp_unslash( (string) $_REQUEST['state'] ) : '',
				'city'                    => isset( $_REQUEST['city'] ) ? wp_unslash( (string) $_REQUEST['city'] ) : '',
				'postcode'                => isset( $_REQUEST['postcode'] ) ? wp_unslash( (string) $_REQUEST['postcode'] ) : '',
				'canonical_location_key'  => isset( $_REQUEST['location_key'] ) ? wp_unslash( (string) $_REQUEST['location_key'] ) : '',
				'area'                    => isset( $_REQUEST['area'] ) ? wp_unslash( (string) $_REQUEST['area'] ) : '',
				'area_key'                => isset( $_REQUEST['area_key'] ) ? wp_unslash( (string) $_REQUEST['area_key'] ) : '',
			]
		);

		if ( $location->isPresent() ) {
			$this->browsing_store->save( $location );
		}

		wp_send_json_success( self::with_basket( $this->build_payload( $product_id, $variation_id, $location->isPresent() ? $location : null, $quantity ), $location ) );
	}

	/**
	 * Tells the page when the basket already goes somewhere else.
	 *
	 * @param array<string, mixed> $payload
	 *
	 * @return array<string, mixed>
	 */
	public static function with_basket( array $payload, MatchingLocation $location ): array {
		$basket = 'ok' === ( $payload['status'] ?? '' ) ? BasketPlace::elsewhere( $location ) : null;

		return null === $basket ? $payload : $payload + [ 'basket' => $basket ];
	}

	/**
	 * @return array{
	 *     status: string,
	 *     message: string,
	 *     options: list<array<string, mixed>>,
	 *     requires_location: bool
	 * }
	 */
	public function build_payload( int $product_id, int $variation_id, ?MatchingLocation $location, int $quantity = 1 ): array {
		PromiseDateSurfaces::asked_for( $location );
		$decision = $this->emergency_control?->product_decision( $product_id, $variation_id > 0 ? $variation_id : null );
		if ( null !== $decision && ! $decision->allowed ) {
			return [ 'status' => 'unavailable', 'message' => EmergencyControlResponse::shopper_message( $decision ), 'options' => [], 'requires_location' => false ];
		}
		if ( ! $this->requirements->is_woocommerce_active() || ! $this->feature_flags->is_enabled( 'enable_product_delivery_selector' ) ) {
			return [
				'status'            => 'error',
				'message'           => __( 'Delivery options are temporarily unavailable. Please try again.', 'cetech-woocommerce-delivery-engine' ),
				'options'           => [],
				'requires_location' => false,
			];
		}

		foreach ( array_filter( [ $product_id, $variation_id ] ) as $id ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
			if ( $product instanceof \WC_Product && ! ProductVisibility::allows( $product ) ) {
				return [
					'status'            => 'unavailable',
					'message'           => __( 'Delivery is currently unavailable for this product.', 'cetech-woocommerce-delivery-engine' ),
					'options'           => [],
					'requires_location' => false,
				];
			}
		}

		$assessment = $this->cart_capture->assess_product_selection( $product_id, $variation_id );
		$all        = $assessment['options'];
		$requires   = $this->location_options->delivery_requires_matching_location( $all );
		$currency   = ShopCurrency::of_cart( 'GHS' );
		$context    = ProductPageQuoteContext::from_request( $product_id, $variation_id, $quantity );
		$filtered   = $this->location_options->filter( $all, $location, $currency, $context );
		$caps       = ProductDeliveryFulfilmentCapabilities::from_options( $all );
		$public     = [];

		foreach ( PickupScheduleSurfaces::for_page( $filtered ) as $option ) {
			$row = $option->toArray();
			$row['estimate_line'] = \CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy::compact_estimate(
				(string) ( $option->estimate_text ?? '' )
			);
			$public[] = $row;
		}

		if ( 'blocked' === $assessment['requirement'] ) {
			return $this->with_capabilities(
				[
					'status'            => 'unavailable',
					'message'           => __( 'Delivery is currently unavailable for this product.', 'cetech-woocommerce-delivery-engine' ),
					'options'           => $public,
					'requires_location' => $requires,
				],
				$caps
			);
		}

		$delivery_visible = array_filter(
			$filtered,
			static fn ( ProductDeliveryOption $option ): bool => FulfilmentChoice::Delivery->value === $option->fulfilment_choice
		);

		if ( $requires && ( ! $location instanceof MatchingLocation || ! $location->isPresent() ) ) {
			return $this->with_capabilities(
				[
					'status'            => 'need_location',
					'message'           => '',
					'options'           => $public,
					'requires_location' => true,
					'locality'          => '',
				],
				$caps
			);
		}

		$precision = $this->precision instanceof ShopperDeliveryLocationPrecision && $location instanceof MatchingLocation
			? $this->precision->evaluate( $location )
			: null;

		if ( $requires && $precision instanceof ShopperLocationPrecision && ! $precision->sufficient ) {
			$pickup_only = array_values(
				array_filter(
					$public,
					static fn ( array $row ): bool => FulfilmentChoice::StorePickup->value === (string) ( $row['fulfilment_choice'] ?? '' )
				)
			);

			return $this->with_capabilities(
				[
					'status'            => 'need_precision',
					'message'           => $precision->public_message,
					'options'           => $pickup_only,
					'requires_location' => true,
					'precision'         => $precision->toArray(),
					'locality'          => $location->publicLocalityLabel(),
				],
				$caps
			);
		}

		if ( $requires && [] === $delivery_visible && $location instanceof MatchingLocation ) {
			$pickup_only = array_filter(
				$filtered,
				static fn ( ProductDeliveryOption $option ): bool => FulfilmentChoice::StorePickup->value === $option->fulfilment_choice
			);

			if ( [] === $pickup_only ) {
				return $this->with_capabilities(
					[
						'status'            => 'unavailable',
						'message'           => __( 'Delivery is not available to this location.', 'cetech-woocommerce-delivery-engine' ),
						'options'           => [],
						'requires_location' => true,
					],
					$caps
				);
			}
		}

		$ok = [
			'status'            => 'ok',
			'message'           => '',
			'options'           => $public,
			'requires_location' => $requires,
			'default_key'       => ProductDeliveryOptionsBuilder::defaultDisplayKey( $filtered ),
			'locality'          => $location instanceof MatchingLocation ? $location->publicLocalityLabel() : '',
		];
		if ( $precision instanceof ShopperLocationPrecision ) {
			$ok['precision'] = $precision->toArray();
		}

		return $this->with_capabilities( $ok, $caps );
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param array{has_delivery: bool, has_pickup: bool, available_choices: list<string>} $caps
	 *
	 * @return array<string, mixed>
	 */
	private function with_capabilities( array $payload, array $caps ): array {
		$payload['has_delivery']      = ! empty( $caps['has_delivery'] );
		$payload['has_pickup']        = ! empty( $caps['has_pickup'] );
		$payload['available_choices'] = $caps['available_choices'];

		return $payload;
	}
}
