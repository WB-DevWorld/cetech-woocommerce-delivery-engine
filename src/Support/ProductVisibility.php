<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Support;

use WC_Product;

/** Whether the person asking may see a product at all. An unpublished one is for staff only. */
final class ProductVisibility {

	/** A variation also needs its parent to be visible. */
	public static function allows( WC_Product $product ): bool {
		$chain = [ $product ];
		if ( $product->is_type( 'variation' ) && $product->get_parent_id() > 0 ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent instanceof WC_Product ) {
				return false;
			}
			$chain[] = $parent;
		}

		foreach ( $chain as $item ) {
			if ( ! method_exists( $item, 'get_status' ) ) {
				continue;
			}
			$status = (string) $item->get_status();
			if ( 'publish' !== $status && ! ( function_exists( 'current_user_can' ) && current_user_can( 'read_post', (int) $item->get_id() ) ) ) {
				return false;
			}
		}

		return true;
	}
}
