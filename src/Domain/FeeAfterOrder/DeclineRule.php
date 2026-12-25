<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\FeeAfterOrder;

/**
 * What the shop promises a customer who wants neither the delivery nor to collect.
 *
 * It chooses the words the customer reads and what staff are told to do. No refund is ever made by
 * the plugin.
 */
enum DeclineRule: string {

	/** Nothing is promised: the shop contacts the customer. The safe start until the owner has decided. */
	case Contact = 'contact';

	/** The shop gives back everything the customer paid. */
	case FullRefund = 'full_refund';

	/** The order stands, and the customer can only collect it. */
	case CollectOnly = 'collect_only';

	/** Said before the order is placed and again with the fee, so the promise is always the same. */
	public function customer_text(): string {
		return match ( $this ) {
			self::Contact     => __( 'If neither suits you, tell us and we will contact you.', 'cetech-woocommerce-delivery-engine' ),
			self::FullRefund  => __( 'If neither suits you, we cancel the order and give back everything you paid.', 'cetech-woocommerce-delivery-engine' ),
			self::CollectOnly => __( 'If you do not accept the fee, you collect the order.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	/** Whether the customer may answer that they want neither. */
	public function allows_declining(): bool {
		return self::CollectOnly !== $this;
	}
}
