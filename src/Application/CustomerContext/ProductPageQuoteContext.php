<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CustomerContext;

/**
 * PDP quote identity: product, variation and current quantity.
 *
 * `order_amount` is set for a line that is in the cart already. Without it the price is worked out
 * for the cart as it will be with this product added.
 */
final class ProductPageQuoteContext {

	public function __construct(
		public readonly int $product_id,
		public readonly int $variation_id,
		public readonly int $quantity,
		public readonly ?string $order_amount = null
	) {
	}

	public static function from_request( int $product_id, int $variation_id, int $quantity, ?string $order_amount = null ): self {
		return new self(
			max( 0, $product_id ),
			max( 0, $variation_id ),
			$quantity > 0 ? $quantity : 1,
			$order_amount
		);
	}
}
