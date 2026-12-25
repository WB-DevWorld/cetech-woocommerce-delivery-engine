<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Returns;

/** How a return ended. Recording one changes no order, stock or payment. */
enum ReturnOutcome: string {

	case Refunded  = 'refunded';
	case Replaced  = 'replaced';
	case Repaired  = 'repaired';
	case SentAgain = 'sent_again';
	case GivenBack = 'given_back';
	case NoRefund  = 'no_refund';

	/** Presentation only. */
	public function label(): string {
		return match ( $this ) {
			self::Refunded  => __( 'Money given back', 'cetech-woocommerce-delivery-engine' ),
			self::Replaced  => __( 'Replaced with another item', 'cetech-woocommerce-delivery-engine' ),
			self::Repaired  => __( 'Repaired', 'cetech-woocommerce-delivery-engine' ),
			self::SentAgain => __( 'Delivered again', 'cetech-woocommerce-delivery-engine' ),
			self::GivenBack => __( 'Goods given back to the customer', 'cetech-woocommerce-delivery-engine' ),
			self::NoRefund  => __( 'Closed without a refund', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
