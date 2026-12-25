<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsPolicyInterface;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeConfigurationRouter;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use WC_Product;

/**
 * The button of a simple product in a product list.
 *
 * "Add to cart" there can only be refused when the product needs a delivery choice, because the list
 * has no place to make it. The button then opens the product instead, as WooCommerce's own button
 * does for a product with sizes. WooCommerce's words are used, so they come translated.
 */
final class ProductListButton {

	private ?bool $everything_needs_choice = null;

	public function __construct(
		private CartDeliverySelectionCapture $capture,
		private SiteWideDefaultsPolicyInterface $defaults,
		private FeatureFlags $flags
	) {
	}

	public function register(): void {
		if ( ! $this->capture->is_capture_enabled() ) {
			return;
		}
		add_filter( 'woocommerce_product_supports', [ $this, 'supports' ], 20, 3 );
		add_filter( 'woocommerce_product_add_to_cart_url', [ $this, 'url' ], 20, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', [ $this, 'text' ], 20, 2 );
		add_filter( 'woocommerce_product_add_to_cart_description', [ $this, 'description' ], 20, 2 );
	}

	public function supports( mixed $supported, mixed $feature = '', mixed $product = null ): mixed {
		return $supported && 'ajax_add_to_cart' === $feature && $this->opens_product( $product ) ? false : $supported;
	}

	public function url( mixed $url, mixed $product = null ): mixed {
		return $product instanceof WC_Product && $this->opens_product( $product ) ? $product->get_permalink() : $url;
	}

	public function text( mixed $text, mixed $product = null ): mixed {
		// phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own words.
		return $this->opens_product( $product ) ? __( 'Select options', 'woocommerce' ) : $text;
	}

	public function description( mixed $text, mixed $product = null ): mixed {
		return $product instanceof WC_Product && $this->opens_product( $product )
			/* translators: %s: product name */
			? sprintf( __( 'Select options for &ldquo;%s&rdquo;', 'woocommerce' ), $product->get_name() ) // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own words.
			: $text;
	}

	private function opens_product( mixed $product ): bool {
		if ( ! $product instanceof WC_Product || ! $product->is_type( 'simple' ) || ! $product->needs_shipping() || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return false;
		}

		// One read for the whole list. With shop-wide settings every shipped product has a choice to
		// make. Asking for each product costs about ten database reads. A shop that sets up products
		// one by one keeps WooCommerce's button.
		return $this->everything_needs_choice ??= $this->has_shop_wide_settings();
	}

	private function has_shop_wide_settings(): bool {
		return $this->flags->is_enabled( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG )
			&& $this->defaults->is_setup_complete() && [] !== $this->defaults->active_profile_keys();
	}
}
