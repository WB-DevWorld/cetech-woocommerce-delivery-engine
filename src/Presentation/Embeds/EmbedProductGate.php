<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

use WC_Product;

/**
 * Which product contexts the public options endpoint answers: published products (and, for a
 * variation, its published parent) that are not password protected and can be bought.
 *
 * A catalog-hidden product keeps a reachable product page in WooCommerce, so it is answered.
 */
final class EmbedProductGate {

	public function allows( int $product_id, int $variation_id = 0 ): bool {
		if ( $product_id <= 0 || $variation_id < 0 || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product || ! self::reachable( $product ) ) {
			return false;
		}

		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent instanceof WC_Product || ! self::reachable( $parent ) ) {
				return false;
			}
		}

		$target = $product;
		if ( $variation_id > 0 ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation instanceof WC_Product || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== $product_id || ! self::reachable( $variation ) ) {
				return false;
			}
			$target = $variation;
		}

		return ! method_exists( $target, 'is_purchasable' ) || true === (bool) $target->is_purchasable();
	}

	private static function reachable( WC_Product $product ): bool {
		if ( method_exists( $product, 'get_status' ) && 'publish' !== (string) $product->get_status() ) {
			return false;
		}

		return ! ( function_exists( 'post_password_required' ) && ! $product->is_type( 'variation' ) && post_password_required( (int) $product->get_id() ) );
	}
}
