<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Pickup;

use CetechDeliveryEngine\Application\Order\PromiseOrderFreeze;
use CetechDeliveryEngine\Application\Pickup\OrderCollectionDays;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleTexts;

/** The planned collection days on the staff order screen. Read-only. */
final class OrderCollectionDayView {

	public function register(): void {
		add_action( 'woocommerce_admin_order_data_after_shipping_address', [ $this, 'render' ], 20, 1 );
	}

	public function render( mixed $order ): void {
		$days = $order instanceof \WC_Order ? OrderCollectionDays::read( $order ) : [];
		if ( [] === $days ) {
			return;
		}
		$names = [];
		foreach ( PromiseOrderFreeze::saved_line_snapshots( $order ) as $line ) {
			$names[ (int) $line->pickup_location_id ] = (string) $line->pickup_location_label;
		}

		echo '<div class="cetech-de-order-collection"><h3>' . esc_html__( 'Planned collection', 'cetech-woocommerce-delivery-engine' ) . '</h3>';
		foreach ( $days as $id => $day ) {
			echo '<p><strong>' . esc_html( PickupScheduleSurfaces::name( $names[ $id ] ?? '' ) ) . '</strong><br />' . esc_html( PickupScheduleTexts::day( $day ) ) . '</p>';
		}
		echo '</div>';
	}
}
