<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Status;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

final class OutForDeliveryEmail extends ShipmentStatusEmail {

	protected function status(): ShipmentStatus {
		return ShipmentStatus::OutForDelivery;
	}

	protected function admin_title(): string {
		return __( 'Order out for delivery', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_subject(): string {
		return __( 'Your order {order_number} is out for delivery', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_heading(): string {
		return __( 'Your order is out for delivery', 'cetech-woocommerce-delivery-engine' );
	}

	protected function default_message(): string {
		return __( 'Your items are with the rider and on the way to you. Please keep your phone close in case the rider needs directions.', 'cetech-woocommerce-delivery-engine' );
	}
}
