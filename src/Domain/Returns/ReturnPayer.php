<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Returns;

/** Who pays for bringing the goods back. A note for staff and customer: nothing is charged by it. */
enum ReturnPayer: string {

	case Undecided = '';
	case Shop      = 'shop';
	case Customer  = 'customer';

	/** Presentation only. */
	public function label(): string {
		return match ( $this ) {
			self::Undecided => __( 'Not decided yet', 'cetech-woocommerce-delivery-engine' ),
			self::Shop      => __( 'The shop pays', 'cetech-woocommerce-delivery-engine' ),
			self::Customer  => __( 'The customer pays', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
