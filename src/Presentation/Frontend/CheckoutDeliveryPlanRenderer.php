<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\Cart\CartLineDeliveryPriceResolver;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy;

/**
 * Compact checkout confirmation of per-item delivery choices.
 *
 * Presentation only. Does not edit addresses or rates.
 */
final class CheckoutDeliveryPlanRenderer {

	public function __construct(
		private FeatureFlags $feature_flags,
		private Requirements $requirements,
		private ?CartLineDeliveryPriceResolver $prices = null
	) {
	}

	public function register(): void {
		if ( ! $this->is_active() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'woocommerce_checkout_before_customer_details', [ $this, 'render' ], 6 );
		add_action( 'woocommerce_checkout_before_order_review', [ $this, 'render' ], 6 );
		add_filter( 'woocommerce_update_order_review_fragments', [ $this, 'refresh_fragment' ] );
	}

	public function enqueue_assets(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}

		$version = defined( 'CETECH_DE_VERSION' ) ? CETECH_DE_VERSION : '0';
		$base    = defined( 'CETECH_DE_URL' ) ? CETECH_DE_URL : '';

		wp_enqueue_style(
			CartCustomerContextEditorRenderer::STYLE_HANDLE,
			$base . 'assets/frontend/cart-customer-context-editor.css',
			[],
			$version
		);
	}

	public function is_active(): bool {
		return $this->feature_flags->is_enabled( 'enable_cart_delivery_selection_capture' )
			&& $this->feature_flags->is_enabled( 'enable_checkout_delivery_selection_validation' )
			&& $this->requirements->is_woocommerce_active();
	}

	/**
	 * WooCommerce redraws only the order review when checkout updates. The box goes with it, so a
	 * collection day or price that has changed is never still shown as the old one.
	 *
	 * @param mixed $fragments HTML by CSS selector.
	 *
	 * @return mixed
	 */
	public function refresh_fragment( mixed $fragments ): mixed {
		$html = is_array( $fragments ) ? $this->html() : '';
		if ( '' !== $html ) {
			$fragments['.cetech-de-delivery-plan'] = $html;
		}

		return $fragments;
	}

	public function render(): void {
		if ( ! empty( $GLOBALS['cetech_de_checkout_plan_rendered'] ) ) {
			return;
		}

		$html = $this->html();
		if ( '' === $html ) {
			return;
		}

		$GLOBALS['cetech_de_checkout_plan_rendered'] = true;
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escapes every value.
	}

	private function html(): string {
		if ( ! $this->is_active() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return '';
		}

		$contents = WC()->cart->get_cart();
		$prices   = $this->prices instanceof CartLineDeliveryPriceResolver ? $this->prices->price_texts_for_cart( $contents ) : [];
		$plan     = CustomerStorefrontCopy::delivery_plan(
			$contents,
			$prices,
			function_exists( 'wc_get_cart_url' ) ? (string) wc_get_cart_url() : ''
		);
		if ( [] === $plan ) {
			return '';
		}

		$html = '<section class="cetech-de-delivery-plan" aria-labelledby="cetech-de-delivery-plan-title">';
		$html .= '<h2 id="cetech-de-delivery-plan-title" class="cetech-de-delivery-plan__title">'
			. esc_html( CustomerStorefrontCopy::your_deliveries() )
			. '</h2>';

		foreach ( $plan as $group ) {
			$html .= '<div class="cetech-de-delivery-plan__group">';
			$html .= '<h3 class="cetech-de-delivery-plan__heading">' . esc_html( (string) ( $group['heading'] ?? '' ) ) . '</h3>';
			foreach ( $group['lines'] as $line ) {
				$html .= '<p class="cetech-de-delivery-plan__line">';
				if ( '' !== (string) ( $line['product'] ?? '' ) ) {
					$html .= '<span class="cetech-de-delivery-plan__product">' . esc_html( (string) $line['product'] ) . '</span> ';
				}
				$html .= '<span class="cetech-de-delivery-plan__offer">' . esc_html( (string) ( $line['line'] ?? $line['estimate'] ?? $line['offer'] ?? '' ) ) . '</span>';
				if ( '' !== (string) ( $line['change_url'] ?? '' ) ) {
					$html .= ' <a class="cetech-de-delivery-plan__change" href="' . esc_url( (string) $line['change_url'] ) . '">' . esc_html( CustomerStorefrontCopy::change() ) . '</a>';
				}
				$html .= '</p>';
			}
			$html .= '</div>';
		}

		return $html . '</section>';
	}
}
