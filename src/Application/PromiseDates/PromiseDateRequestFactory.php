<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseDates;

use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionSessionData;
use CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult;
use CetechDeliveryEngine\Application\ProductRule\ResolvedProductDeliveryRule;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * Builds a PromiseDateRequest on the server from facts the plugin already holds: the product or
 * variation, the chosen Delivery Option, the committed destination (its Delivery Area), the
 * logistics profile of the resolved rule and the fulfilment availability.
 *
 * Nothing here reads a browser-sent date. A fact that cannot be established stays null, so the
 * provider decides (and returns no promise rather than guessing). Pickup is never asked: in M3
 * Store Pickup keeps its M2 readiness text.
 */
final class PromiseDateRequestFactory {

	private const AVAILABILITY_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/';

	/** @var \Closure(array<string, mixed>): ?int */
	private \Closure $zone_for_destination;

	/** @var \Closure(): ?array<string, mixed> */
	private \Closure $shopper_destination;

	/** @var \Closure(): ?array<string, mixed> */
	private \Closure $customer_destination;

	/** @var \Closure(int): int */
	private \Closure $parent_of_variation;

	/** @var \Closure(): int */
	private \Closure $product_page_quantity;

	/** @var array<string, int|null> */
	private array $zones = [];

	/**
	 * @param (callable(array<string, mixed>): ?int)|null $zone_for_destination  Primary matching Delivery Area for a WooCommerce destination.
	 * @param (callable(): ?array<string, mixed>)|null    $shopper_destination   The product-page browsing location as a WooCommerce destination.
	 * @param (callable(): ?array<string, mixed>)|null    $customer_destination  The checkout shipping destination, used when a cart line has none of its own.
	 * @param (callable(int): int)|null                    $parent_of_variation   Parent product id of a variation id.
	 * @param (callable(): int)|null                       $product_page_quantity The quantity on the product form.
	 */
	public function __construct(
		?callable $zone_for_destination = null,
		?callable $shopper_destination = null,
		?callable $customer_destination = null,
		?callable $parent_of_variation = null,
		?callable $product_page_quantity = null
	) {
		$this->zone_for_destination  = null === $zone_for_destination ? static fn (): ?int => null : \Closure::fromCallable( $zone_for_destination );
		$this->shopper_destination   = null === $shopper_destination ? static fn (): ?array => null : \Closure::fromCallable( $shopper_destination );
		$this->customer_destination  = null === $customer_destination ? self::woo_customer_destination( ... ) : \Closure::fromCallable( $customer_destination );
		$this->parent_of_variation   = null === $parent_of_variation ? self::woo_parent_of_variation( ... ) : \Closure::fromCallable( $parent_of_variation );
		$this->product_page_quantity = null === $product_page_quantity ? self::request_quantity( ... ) : \Closure::fromCallable( $product_page_quantity );
	}

	/**
	 * A product-page Delivery card (simple product, variation, or the AJAX option payloads).
	 */
	public function for_product_option( ProductDeliveryOption $option, ProductRuleResolutionResult $resolution, \DateTimeImmutable $at ): ?PromiseDateRequest {
		if ( FulfilmentChoice::Delivery->value !== $option->fulfilment_choice || null === $option->delivery_offer_id || $option->delivery_offer_id < 1 ) {
			return null;
		}

		$target_id = $resolution->input_target_id;
		if ( $target_id < 1 ) {
			return null;
		}

		if ( 'variation' === $resolution->input_target_type ) {
			$variation_id = $target_id;
			$product_id   = $this->safe_int( fn (): int => ( $this->parent_of_variation )( $variation_id ) );
		} elseif ( 'product' === $resolution->input_target_type ) {
			$variation_id = 0;
			$product_id   = $target_id;
		} else {
			return null;
		}

		$rule    = $resolution->chosen_rules[ $option->fulfilment_availability ] ?? null;
		$profile = $rule instanceof ResolvedProductDeliveryRule ? $rule->logistics_profile_id : null;

		return $this->request(
			$product_id,
			$variation_id,
			$option->delivery_offer_id,
			$this->zone( $this->safe_destination( $this->shopper_destination ) ),
			$profile,
			$option->fulfilment_availability,
			$at,
			$this->safe_int( $this->product_page_quantity )
		);
	}

	/**
	 * A cart line with a captured Delivery selection (Classic and Blocks cart and checkout).
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public function for_cart_item( array $cart_item, \DateTimeImmutable $at ): ?PromiseDateRequest {
		if ( ! empty( $cart_item[ CartDeliverySelectionCapture::CART_NEEDS_RESELECTION_KEY ] ) ) {
			return null;
		}

		$intent = CartDeliverySelectionSessionData::normalizeIntent( $cart_item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null );
		if ( null === $intent || FulfilmentChoice::Delivery->value !== (string) ( $intent['fulfilment_choice'] ?? '' ) ) {
			return null;
		}

		$offer_id = isset( $intent['delivery_offer_id'] ) ? (int) $intent['delivery_offer_id'] : 0;
		if ( $offer_id < 1 ) {
			return null;
		}

		$product_id   = (int) ( $intent['product_id'] ?? 0 );
		$product_id   = $product_id > 0 ? $product_id : (int) ( $cart_item['product_id'] ?? 0 );
		$variation_id = isset( $intent['variation_id'] ) ? (int) $intent['variation_id'] : (int) ( $cart_item['variation_id'] ?? 0 );
		$profile      = isset( $intent['logistics_profile_id'] ) ? (int) $intent['logistics_profile_id'] : null;

		return $this->request(
			$product_id,
			max( 0, $variation_id ),
			$offer_id,
			$this->zone( $this->cart_item_destination( $cart_item ) ),
			$profile,
			(string) ( $intent['fulfilment_availability'] ?? '' ),
			$at,
			(int) ( $cart_item['quantity'] ?? 1 )
		);
	}

	/**
	 * One alternative Delivery Option offered for a captured cart line (the "Change" panel of the
	 * Classic cart editor and of the Blocks line editor). Same product, variation, destination and
	 * quantity as the line; the alternative's own Delivery Option and fulfilment availability. The
	 * line's logistics profile is used only for an alternative of the same fulfilment availability
	 * (the same resolved rule); otherwise it stays unknown rather than borrowed from another rule.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public function for_cart_alternative( array $cart_item, ProductDeliveryOption $option, \DateTimeImmutable $at ): ?PromiseDateRequest {
		if ( ! empty( $cart_item[ CartDeliverySelectionCapture::CART_NEEDS_RESELECTION_KEY ] ) ) {
			return null;
		}

		if ( ! $option->is_available || FulfilmentChoice::Delivery->value !== $option->fulfilment_choice || null === $option->delivery_offer_id || $option->delivery_offer_id < 1 ) {
			return null;
		}

		$intent = CartDeliverySelectionSessionData::normalizeIntent( $cart_item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ?? null );
		if ( null === $intent ) {
			return null;
		}

		$product_id   = (int) ( $intent['product_id'] ?? 0 );
		$product_id   = $product_id > 0 ? $product_id : (int) ( $cart_item['product_id'] ?? 0 );
		$variation_id = isset( $intent['variation_id'] ) ? (int) $intent['variation_id'] : (int) ( $cart_item['variation_id'] ?? 0 );
		$same_rule    = (string) ( $intent['fulfilment_availability'] ?? '' ) === $option->fulfilment_availability;
		$profile      = $same_rule && isset( $intent['logistics_profile_id'] ) ? (int) $intent['logistics_profile_id'] : null;

		return $this->request(
			$product_id,
			max( 0, $variation_id ),
			$option->delivery_offer_id,
			$this->zone( $this->cart_item_destination( $cart_item ) ),
			$profile,
			$option->fulfilment_availability,
			$at,
			(int) ( $cart_item['quantity'] ?? 1 )
		);
	}

	private function request(
		int $product_id,
		int $variation_id,
		int $offer_id,
		?int $zone_id,
		?int $profile_id,
		string $availability,
		\DateTimeImmutable $at,
		int $quantity
	): ?PromiseDateRequest {
		if ( $product_id < 1 ) {
			return null;
		}

		$availability = sanitize_key( $availability );

		try {
			// Promise rules are saved for the product a translation was made from.
			return new PromiseDateRequest(
				StorefrontLanguage::settings_id( 'product', $product_id ),
				StorefrontLanguage::settings_id( 'variation', $variation_id ),
				PromiseDateRequest::CHOICE_DELIVERY,
				$offer_id,
				null !== $zone_id && $zone_id > 0 ? $zone_id : null,
				null !== $profile_id && $profile_id > 0 ? $profile_id : null,
				1 === preg_match( self::AVAILABILITY_PATTERN, $availability ) ? $availability : null,
				$at,
				max( 1, $quantity )
			);
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * The line's own committed destination (complete address, then matching location), else the
	 * checkout shipping destination. Same order as the shipping package the line is priced in.
	 *
	 * @param array<string, mixed> $cart_item
	 *
	 * @return array<string, mixed>|null
	 */
	private function cart_item_destination( array $cart_item ): ?array {
		$context = CustomerCartContext::fromCartItem( $cart_item );
		if ( $context instanceof CustomerCartContext ) {
			$destination = $context->toWcPackageDestination();
			if ( '' !== trim( (string) ( $destination['country'] ?? '' ) ) ) {
				return $destination;
			}
		}

		return $this->safe_destination( $this->customer_destination );
	}

	/**
	 * @param array<string, mixed>|null $destination
	 */
	private function zone( ?array $destination ): ?int {
		if ( null === $destination || '' === trim( (string) ( $destination['country'] ?? '' ) ) ) {
			return null;
		}

		$key = hash( 'sha256', (string) wp_json_encode( $destination ) );
		if ( ! array_key_exists( $key, $this->zones ) ) {
			try {
				$zone = ( $this->zone_for_destination )( $destination );
				$this->zones[ $key ] = is_int( $zone ) && $zone > 0 ? $zone : null;
			} catch ( \Throwable ) {
				$this->zones[ $key ] = null;
			}
		}

		return $this->zones[ $key ];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function safe_destination( \Closure $source ): ?array {
		try {
			$destination = $source();
		} catch ( \Throwable ) {
			return null;
		}

		return is_array( $destination ) ? $destination : null;
	}

	private function safe_int( \Closure $source ): int {
		try {
			$value = $source();
		} catch ( \Throwable ) {
			return 0;
		}

		return is_int( $value ) ? $value : 0;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function woo_customer_destination(): ?array {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}

		$customer = WC()->customer ?? null;
		if ( ! is_object( $customer ) || ! method_exists( $customer, 'get_shipping_country' ) ) {
			return null;
		}

		return [
			'country'  => (string) $customer->get_shipping_country(),
			'state'    => (string) $customer->get_shipping_state(),
			'city'     => (string) $customer->get_shipping_city(),
			'postcode' => (string) $customer->get_shipping_postcode(),
		];
	}

	public static function woo_parent_of_variation( int $variation_id ): int {
		if ( $variation_id < 1 || ! function_exists( 'wc_get_product' ) ) {
			return 0;
		}

		$product = wc_get_product( $variation_id );

		return is_object( $product ) && method_exists( $product, 'get_parent_id' ) ? (int) $product->get_parent_id() : 0;
	}

	public static function request_quantity(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display quantity, the same one the product form posts.
		$raw = $_REQUEST['quantity'] ?? 1;

		return is_scalar( $raw ) ? max( 1, (int) $raw ) : 1;
	}
}
