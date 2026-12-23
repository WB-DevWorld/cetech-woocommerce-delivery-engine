<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Status;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

final class ReadyForCollectionEmail extends ShipmentStatusEmail {

	protected function status(): ShipmentStatus {
		return ShipmentStatus::ReadyForCollection;
	}

	protected function admin_title(): string {
		return __( 'Order ready for collection', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_subject(): string {
		return __( 'Your order {order_number} is ready to collect', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_heading(): string {
		return __( 'Your items are ready for collection', 'cetech-woocommerce-delivery-engine' );
	}

	protected function default_message(): string {
		return $this->has_contact_number()
			? __( 'Your items are set aside and ready for you to collect. Please bring your order number and the name on the order. We’ll keep your items for 7 days. If you need longer, or someone else will collect them, please call or message us on {contact_number}, or reply to this email.', 'cetech-woocommerce-delivery-engine' )
			: __( 'Your items are set aside and ready for you to collect. Please bring your order number and the name on the order. We’ll keep your items for 7 days. If you need longer, or someone else will collect them, please tell us.', 'cetech-woocommerce-delivery-engine' );
	}
}
