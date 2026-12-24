<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Status;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

final class DispatchedEmail extends ShipmentStatusEmail {

	protected function status(): ShipmentStatus {
		return ShipmentStatus::Dispatched;
	}

	protected function admin_title(): string {
		return __( 'Order dispatched', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_subject(): string {
		return __( 'Your order {order_number} has left our store', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_heading(): string {
		return __( 'Your order has been dispatched', 'cetech-woocommerce-delivery-engine' );
	}

	protected function default_message(): string {
		return __( 'The items below have been dispatched. They have not been delivered yet.', 'cetech-woocommerce-delivery-engine' );
	}
}
