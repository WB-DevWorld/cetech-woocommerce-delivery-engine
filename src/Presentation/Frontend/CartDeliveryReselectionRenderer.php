<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\Cart\CartDeliveryReselectionService;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Presentation\Shared\CartDeliveryUiAnchor;
use CetechDeliveryEngine\Presentation\Shared\DeliveryPresentationLabels;

/**
 * Classic Cart inline delivery reselection for lines whose options changed.
 *
 * Reuses ProductDeliveryOptionsBuilder output from Capture::assess_product_selection.
 *
 * The block is never appended to the `woocommerce_cart_item_name` filter: the
 * cart, checkout review and mini-cart templates print that filter through
 * `wp_kses_post()`, whose post allowlist has no `<input>` and no `form`
 * attribute on `<button>`, so the radios and the submit binding would be
 * stripped (M2 acceptance C10/C13). It is printed through hooks WooCommerce
 * echoes unfiltered instead: the `woocommerce_after_cart_item_name` action in
 * the cart, and the `woocommerce_checkout_cart_item_quantity` and
 * `woocommerce_widget_cart_item_quantity` filters in the checkout review and
 * the mini-cart.
 */
final class CartDeliveryReselectionRenderer {

	public const STYLE_HANDLE = 'cetech-de-cart-delivery-reselection';

	public const CART_LINE_ACTION      = 'woocommerce_after_cart_item_name';
	public const CHECKOUT_LINE_FILTER  = 'woocommerce_checkout_cart_item_quantity';
	public const MINI_CART_LINE_FILTER = 'woocommerce_widget_cart_item_quantity';

	public function __construct(
		private FeatureFlags $feature_flags,
		private Requirements $requirements,
		private CartDeliverySelectionCapture $cart_capture
	) {
	}

	public function register(): void {
		if ( ! $this->is_active() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( self::CART_LINE_ACTION, [ $this, 'render_after_cart_item_name' ], 10, 2 );
		add_filter( self::CHECKOUT_LINE_FILTER, [ $this, 'append_to_item_quantity' ], 20, 3 );
		add_filter( self::MINI_CART_LINE_FILTER, [ $this, 'append_to_item_quantity' ], 20, 3 );
		add_action( 'woocommerce_after_cart', [ $this, 'render_deferred_forms' ], 6 );
		add_action( 'woocommerce_after_checkout_form', [ $this, 'render_deferred_forms' ], 6 );
		add_action( 'woocommerce_after_mini_cart', [ $this, 'render_deferred_forms' ], 6 );
	}

	public function render_deferred_forms(): void {
		echo CartExternalFormBuffer::drain(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer returns escaped HTML.
	}

	public function is_active(): bool {
		return $this->feature_flags->is_enabled( 'enable_cart_delivery_selection_capture' )
			&& $this->feature_flags->is_enabled( 'enable_product_delivery_selector' )
			&& $this->requirements->is_woocommerce_active();
	}

	public function enqueue_assets(): void {
		if ( ! $this->should_enqueue() ) {
			return;
		}

		$version = defined( 'CETECH_DE_VERSION' ) ? CETECH_DE_VERSION : '0';
		$base    = defined( 'CETECH_DE_URL' ) ? CETECH_DE_URL : '';

		wp_enqueue_style(
			self::STYLE_HANDLE,
			$base . 'assets/frontend/cart-delivery-reselection.css',
			[],
			$version
		);
	}

	/**
	 * Classic cart: `woocommerce_after_cart_item_name` echoes its output unfiltered.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public function render_after_cart_item_name( array $cart_item, $cart_item_key ): void {
		echo $this->block_for_line( $cart_item, $cart_item_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer returns escaped HTML.
	}

	/**
	 * Checkout review and mini-cart: the quantity filters are echoed unfiltered by WooCommerce.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public function append_to_item_quantity( $quantity_html, array $cart_item, $cart_item_key ): string {
		$quantity_html = (string) $quantity_html;

		return $quantity_html . $this->block_for_line( $cart_item, $cart_item_key );
	}

	/**
	 * @param array<string, mixed> $cart_item
	 */
	public function block_for_line( array $cart_item, $cart_item_key ): string {
		if ( empty( $cart_item[ CartDeliverySelectionCapture::CART_NEEDS_RESELECTION_KEY ] ) ) {
			return '';
		}

		return $this->render_form( (string) $cart_item_key, $cart_item );
	}

	/**
	 * @param array<string, mixed> $cart_item
	 */
	public function render_form( string $cart_item_key, array $cart_item ): string {
		$product_id   = (int) ( $cart_item['product_id'] ?? 0 );
		$variation_id = (int) ( $cart_item['variation_id'] ?? 0 );
		$assessment   = $this->cart_capture->assess_product_selection( $product_id, $variation_id );
		$options      = array_values(
			array_filter(
				$assessment['options'],
				static fn ( ProductDeliveryOption $option ): bool => $option->is_available
			)
		);
		$options      = PromiseDateSurfaces::open_for_cart_line( $cart_item, $options );

		if ( [] === $options ) {
			return $this->render_reselection( $cart_item_key, [] );
		}

		return $this->render_reselection( $cart_item_key, $options );
	}

	/**
	 * @param list<ProductDeliveryOption> $options
	 */
	public function render_reselection( string $cart_item_key, array $options ): string {
		if ( [] === $options ) {
			return '<div class="cetech-de-cart-reselection" role="status"><p>'
				. esc_html__( 'Delivery is currently unavailable for this product. Please contact the store.', 'cetech-woocommerce-delivery-engine' )
				. '</p></div>';
		}

		$action  = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '';
		$form_id = CartDeliveryUiAnchor::reselection_form_id_for_cart_item_key( $cart_item_key );
		$html    = '<div class="cetech-de-cart-reselection" data-cetech-de-form-id="' . esc_attr( $form_id ) . '">';
		$html   .= '<p class="cetech-de-cart-reselection__message">'
			. esc_html__( 'Delivery options for this item have changed. Choose an option to continue.', 'cetech-woocommerce-delivery-engine' )
			. '</p>';

		foreach ( PickupScheduleSurfaces::for_page( $options ) as $option ) {
			$id    = 'cetech-de-cart-reselect-' . sanitize_html_class( $cart_item_key ) . '-' . md5( $option->display_key );
			$label = $this->option_label( $option );
			$html .= '<label class="cetech-de-cart-reselection__option" for="' . esc_attr( $id ) . '">';
			$html .= '<input type="radio" id="' . esc_attr( $id ) . '" name="' . esc_attr( CartDeliverySelectionCapture::POST_FIELD ) . '" value="' . esc_attr( $option->display_key ) . '" form="' . esc_attr( $form_id ) . '" required />';
			$html .= '<span>' . esc_html( $label ) . '</span>';
			$html .= '</label>';
		}

		$html .= '<button type="submit" class="button" form="' . esc_attr( $form_id ) . '">'
			. esc_html__( 'Update delivery option', 'cetech-woocommerce-delivery-engine' )
			. '</button>';
		$html .= '</div>';

		$shell  = '<form id="' . esc_attr( $form_id ) . '" class="cetech-de-cart-reselection__form" method="post" action="' . esc_url( $action ) . '">';
		$shell .= '<input type="hidden" name="' . esc_attr( CartDeliveryReselectionService::POST_ACTION ) . '" value="1" />';
		$shell .= '<input type="hidden" name="' . esc_attr( CartDeliveryReselectionService::POST_CART_ITEM_KEY ) . '" value="' . esc_attr( $cart_item_key ) . '" />';
		$shell .= wp_nonce_field( CartDeliveryReselectionService::NONCE_ACTION, '_wpnonce', true, false );
		$shell .= '</form>';
		CartExternalFormBuffer::queue( $form_id, $shell );

		return $html;
	}

	private function option_label( ProductDeliveryOption $option ): string {
		$label = trim( (string) $option->delivery_offer_public_label );

		if ( '' === $label && FulfilmentChoice::StorePickup->value === $option->fulfilment_choice ) {
			$label = trim( (string) $option->pickup_location_label );
			$label = '' !== $label ? $label : __( 'Store pickup', 'cetech-woocommerce-delivery-engine' );
		}

		if ( '' === $label ) {
			$label = __( 'Delivery option', 'cetech-woocommerce-delivery-engine' );
		}

		$estimate = DeliveryPresentationLabels::strip_estimated_prefix( (string) $option->estimate_text );

		if ( '' !== $estimate ) {
			$label .= ' — ' . $estimate;
		}

		return $label;
	}

	private function should_enqueue(): bool {
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return true;
		}

		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return true;
		}

		// The mini-cart shows the same form on any page while a line waits for a new choice.
		$cart = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->cart ?? null ) : null;
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return false;
		}
		foreach ( $cart->get_cart() as $line ) {
			if ( is_array( $line ) && ! empty( $line[ CartDeliverySelectionCapture::CART_NEEDS_RESELECTION_KEY ] ) ) {
				return true;
			}
		}

		return false;
	}
}
