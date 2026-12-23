<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Status;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

final class DeliveredEmail extends ShipmentStatusEmail {

	protected function status(): ShipmentStatus {
		return ShipmentStatus::Delivered;
	}

	protected function admin_title(): string {
		return __( 'Order delivered', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_subject(): string {
		return __( 'Your order {order_number} was delivered', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_heading(): string {
		return __( 'Your items were delivered', 'cetech-woocommerce-delivery-engine' );
	}

	protected function default_message(): string {
		return $this->has_contact_number()
			? __( 'We’ve recorded the items below as delivered. If you didn’t receive them, or something is wrong, call or message us on {contact_number}, or reply to this email, and we’ll look into it.', 'cetech-woocommerce-delivery-engine' )
			: __( 'We’ve recorded the items below as delivered. If you didn’t receive them, or something is wrong, reply to this email and we’ll look into it.', 'cetech-woocommerce-delivery-engine' );
	}
}
