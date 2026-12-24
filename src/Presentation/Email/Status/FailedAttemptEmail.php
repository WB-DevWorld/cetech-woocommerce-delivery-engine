<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Status;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

final class FailedAttemptEmail extends ShipmentStatusEmail {

	protected function status(): ShipmentStatus {
		return ShipmentStatus::FailedAttempt;
	}

	protected function admin_title(): string {
		return __( 'Delivery attempt failed', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_subject(): string {
		return __( 'We couldn’t deliver your order {order_number}', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_heading(): string {
		return __( 'We couldn’t deliver your order this time', 'cetech-woocommerce-delivery-engine' );
	}

	protected function default_message(): string {
		return $this->has_contact_number()
			? __( 'We tried to deliver the items below but couldn’t complete the delivery. Please call or message us on {contact_number}, or reply to this email, so we can arrange another attempt.', 'cetech-woocommerce-delivery-engine' )
			: __( 'We tried to deliver the items below but couldn’t complete the delivery. Please reply to this email with the best phone number and time to reach you, so we can arrange another attempt.', 'cetech-woocommerce-delivery-engine' );
	}
}
