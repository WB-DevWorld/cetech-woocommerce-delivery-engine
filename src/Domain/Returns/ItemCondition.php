<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Returns;

/** What staff saw when the goods arrived. Only staff see it. */
enum ItemCondition: string {

	case Good       = 'good';
	case Used       = 'used';
	case Damaged    = 'damaged';
	case Incomplete = 'incomplete';

	/** Presentation only. */
	public function label(): string {
		return match ( $this ) {
			self::Good       => __( 'Good, can be sold again', 'cetech-woocommerce-delivery-engine' ),
			self::Used       => __( 'Used or opened', 'cetech-woocommerce-delivery-engine' ),
			self::Damaged    => __( 'Damaged or faulty', 'cetech-woocommerce-delivery-engine' ),
			self::Incomplete => __( 'Parts missing', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
