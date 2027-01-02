<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Checkout;

use CetechDeliveryEngine\Application\Cart\CartCustomerContextMutationService;
use CetechDeliveryEngine\Application\CustomerContext\ApplyCustomerContextToEligibleLinesService;
use CetechDeliveryEngine\Application\Shipping\DeliveryGroupIdentity;
use CetechDeliveryEngine\Domain\CustomerContext\DeliveryAddress;
use CetechDeliveryEngine\Presentation\Shared\CartDeliveryUiAnchor;
use CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy;

/**
 * Lets delivery items use the address the customer types at checkout (Classic and Blocks).
 *
 * The product page asks only for a place, so the street comes from the checkout form. Whenever
 * WooCommerce hears of a new checkout address, and again when the order is placed, each item without
 * an address of its own takes it, if it lies in the place chosen for that item. Otherwise the item
 * keeps its place and the customer is told why the address does not fit.
 */
final class CheckoutAddressFollower {

	private const STATUS_CLASS = 'cetech-de-checkout-address-status';

	/** @var array<string, array{name: string, reason: string, place: string, town?: string, town_region?: string, address_region?: string}>|null */
	private ?array $refused = null;

	/** Tells the last check before payment which lines this class moved, so that it expects them in the order. */
	private ?\Closure $lines_moved;

	public function __construct(
		private CheckoutAddressPolicy $policy,
		private ApplyCustomerContextToEligibleLinesService $lines,
		private CartCustomerContextMutationService $mutation,
		?callable $lines_moved = null
	) {
		$this->lines_moved = null === $lines_moved ? null : \Closure::fromCallable( $lines_moved );
	}

	public function register(): void {
		if ( ! $this->policy->is_active() ) {
			return;
		}

		// A returning customer's saved address, before either checkout is drawn.
		add_action( 'template_redirect', [ $this, 'on_checkout_page' ], 20, 0 );
		// Items added after the checkout was opened, before the cart page counts the deliveries.
		add_action( 'template_redirect', [ $this, 'on_cart_page' ], 20, 0 );

		// Classic: the refresh after each address change, then placing the order. Both run before saved rates are dropped.
		add_action( 'woocommerce_checkout_update_order_review', [ $this, 'on_order_review' ], 5, 0 );
		add_action( 'woocommerce_checkout_process', [ $this, 'on_place_order' ], 50, 0 );
		add_action( 'woocommerce_before_checkout_form', [ $this, 'render_status' ], 9, 0 );
		add_filter( 'woocommerce_update_order_review_fragments', [ $this, 'add_status_fragment' ] );

		// Blocks: the same two moments.
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', [ $this, 'on_store_customer' ], 15, 1 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ $this, 'on_store_customer' ], 3, 1 );
	}

	public function on_checkout_page(): void {
		if ( ! function_exists( 'is_checkout' ) || is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		// WooCommerce does not count a second page that holds the checkout block.
		if ( ! is_checkout() && ! has_block( 'woocommerce/checkout' ) ) {
			return;
		}

		$this->follow( $this->customer_address() );
	}

	/**
	 * After a visit to the checkout, an item has the full address and one added later only its town.
	 * Without this the cart page counts two deliveries, and the checkout only one.
	 */
	public function on_cart_page(): void {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
			return;
		}
		$cart    = $this->cart();
		$address = $this->customer_address();
		// With one delivery there is nothing to join, and a missing street must not undo what the checkout did.
		if ( null !== $cart && self::has_several_deliveries( $cart->get_cart() ) && DeliveryAddress::fromInput( $this->policy->canonicalize_checkout_address( $address ) )->isComplete() ) {
			$this->follow( $address );
		}
	}

	/** @param array<string, mixed> $contents */
	public static function has_several_deliveries( array $contents ): bool {
		$groups = [];
		foreach ( $contents as $item ) {
			$group = is_array( $item ) ? DeliveryGroupIdentity::fromCartItem( $item ) : null;
			if ( null !== $group && ! DeliveryGroupIdentity::is_pickup_group( $group ) ) {
				$groups[ $group ] = true;
			}
		}
		return count( $groups ) > 1;
	}

	/** WooCommerce has checked the nonce; the s_ fields are the shipping address, or billing when that is the one in use. */
	public function on_order_review(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$this->follow(
			[
				'country'   => $this->posted( 's_country' ),
				'state'     => $this->posted( 's_state' ),
				'city'      => $this->posted( 's_city' ),
				'postcode'  => $this->posted( 's_postcode' ),
				'address_1' => $this->posted( 's_address' ),
				'address_2' => $this->posted( 's_address_2' ),
			]
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public function on_place_order(): void {
		$ship_elsewhere = '' !== $this->posted( 'ship_to_different_address' )
			&& ! ( function_exists( 'wc_ship_to_billing_address_only' ) && wc_ship_to_billing_address_only() );
		$prefix         = $ship_elsewhere ? 'shipping_' : 'billing_';
		$address        = [];

		foreach ( [ 'country', 'state', 'city', 'postcode', 'address_1', 'address_2', 'first_name', 'last_name', 'company', 'phone' ] as $field ) {
			$address[ $field ] = $this->posted( $prefix . $field );
		}

		$this->follow( $address );
	}

	public function on_store_customer( mixed $customer ): void {
		$this->follow( $this->customer_address( $customer ) );
	}

	/**
	 * Why an item cannot use the checkout address, or null when it can or no address was typed yet.
	 */
	public function explain( string $cart_item_key ): ?string {
		$row = $this->refused()[ $cart_item_key ] ?? null;

		return null === $row ? null : $this->message( $row );
	}

	/** @return array<string, string> Cart item key => what to tell the customer. */
	public function explanations(): array {
		return array_filter( array_map( [ $this, 'message' ], $this->refused() ) );
	}

	public function render_status(): void {
		echo $this->status_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns escaped HTML.
	}

	/**
	 * @param mixed $fragments
	 *
	 * @return mixed
	 */
	public function add_status_fragment( $fragments ) {
		if ( is_array( $fragments ) ) {
			$fragments[ '.' . self::STATUS_CLASS ] = $this->status_html();
		}

		return $fragments;
	}

	/** Not a WooCommerce notice: the checkout page removes those after every refused order. */
	private function status_html(): string {
		$rows = $this->explanations();
		$html = '<div class="' . self::STATUS_CLASS . '" role="status">';

		foreach ( array_unique( $rows ) as $message ) {
			$html .= '<p>' . esc_html( $message ) . '</p>';
		}

		if ( [] !== $rows ) {
			$cart_url = function_exists( 'wc_get_cart_url' ) ? (string) wc_get_cart_url() : '';
			$html    .= '<p><a href="' . esc_url( CartDeliveryUiAnchor::cart_url( $cart_url, CartDeliveryUiAnchor::for_cart_item_key( (string) array_key_first( $rows ) ) ) ) . '">'
				. esc_html( CustomerStorefrontCopy::change_delivery_in_cart() ) . '</a></p>';
		}

		return $html . '</div>';
	}

	/** @param array<string, mixed> $address */
	private function follow( array $address ): void {
		$cart = $this->cart();
		if ( null === $cart ) {
			return;
		}

		$before        = $cart->get_cart();
		$outcome       = $this->lines->followCheckoutAddress( $before, $this->policy->canonicalize_checkout_address( $address ) );
		$this->refused = $outcome['refused'];

		if ( $outcome['changed'] ) {
			if ( null !== $this->lines_moved ) {
				( $this->lines_moved )( $before, $outcome['contents'] );
			}
			$this->mutation->commitToCart( $outcome['contents'] );
		}
	}

	/** @return array<string, array{name: string, reason: string, place: string, town?: string, town_region?: string, address_region?: string}> */
	private function refused(): array {
		if ( null === $this->refused ) {
			$cart          = $this->cart();
			$this->refused = null === $cart ? [] : $this->lines->followCheckoutAddress( $cart->get_cart(), $this->policy->canonicalize_checkout_address( $this->customer_address() ) )['refused'];
		}

		return $this->refused;
	}

	/** @param array{name: string, reason: string, place: string, town?: string, town_region?: string, address_region?: string} $row */
	private function message( array $row ): ?string {
		return match ( $row['reason'] ) {
			ApplyCustomerContextToEligibleLinesService::REFUSED_OTHER_PLACE => CustomerStorefrontCopy::checkout_address_elsewhere( $row['name'], $row['place'] ),
			ApplyCustomerContextToEligibleLinesService::REFUSED_NOT_SERVED  => CustomerStorefrontCopy::checkout_address_not_served( $row['name'] ),
			ApplyCustomerContextToEligibleLinesService::REFUSED_TOWN_REGION => CustomerStorefrontCopy::town_in_other_region( $row['town'] ?? '', $row['town_region'] ?? '', $row['address_region'] ?? '' ),
			default                                                       => null,
		};
	}

	/** @return array<string, string> */
	private function customer_address( mixed $customer = null ): array {
		$customer = is_object( $customer ) ? $customer : ( function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->customer ?? null ) : null );
		$address  = [];

		foreach ( [ 'country', 'state', 'city', 'postcode', 'address_1', 'address_2', 'first_name', 'last_name', 'company', 'phone' ] as $field ) {
			$getter            = 'get_shipping_' . $field;
			$address[ $field ] = is_object( $customer ) && method_exists( $customer, $getter ) ? (string) $customer->$getter() : '';
		}

		return $address;
	}

	private function posted( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the nonce before these hooks.
		$value = $_POST[ $key ] ?? '';

		return is_scalar( $value ) ? sanitize_text_field( wp_unslash( (string) $value ) ) : '';
	}

	private function cart(): ?object {
		$cart = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->cart ?? null ) : null;

		return is_object( $cart ) ? $cart : null;
	}
}
