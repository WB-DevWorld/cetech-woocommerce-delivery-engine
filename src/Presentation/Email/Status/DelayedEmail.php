<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Status;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

final class DelayedEmail extends ShipmentStatusEmail {

	protected function status(): ShipmentStatus {
		return ShipmentStatus::Delayed;
	}

	protected function admin_title(): string {
		return __( 'Order delayed', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_subject(): string {
		return __( 'Your order {order_number} is delayed', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_heading(): string {
		return __( 'Your order is taking longer than planned', 'cetech-woocommerce-delivery-engine' );
	}

	protected function default_message(): string {
		return __( 'The items below are delayed. We’re sorry about the wait. You don’t need to do anything right now.', 'cetech-woocommerce-delivery-engine' );
	}
}
