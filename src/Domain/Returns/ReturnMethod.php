<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Returns;

/** How the goods come back. */
enum ReturnMethod: string {

	case CustomerBrings = 'customer_brings';
	case ShopCollects   = 'shop_collects';
	case CustomerSends  = 'customer_sends';
	case Undelivered    = 'undelivered';

	/** Presentation only. */
	public function label(): string {
		return match ( $this ) {
			self::CustomerBrings => __( 'The customer brings it to the shop', 'cetech-woocommerce-delivery-engine' ),
			self::ShopCollects   => __( 'The shop collects it from the customer', 'cetech-woocommerce-delivery-engine' ),
			self::CustomerSends  => __( 'The customer sends it with a courier, bus or station', 'cetech-woocommerce-delivery-engine' ),
			self::Undelivered    => __( 'The rider, courier or station brings it back', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
