<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use PHPUnit\Framework\TestCase;

final class ShipmentStatusTest extends TestCase {

	public function test_machine_codes_are_stable(): void {
		self::assertSame(
			[
				'awaiting_fulfilment',
				'processing',
				'dispatched',
				'in_transit',
				'delayed',
				'delivered',
				'cancelled',
				'out_for_delivery',
				'failed_attempt',
				'returned_to_store',
				'ready_for_collection',
				'collected',
			],
			ShipmentStatus::values()
		);
	}

	public function test_pickups_and_deliveries_never_share_their_final_statuses(): void {
		$only_delivery = [ 'dispatched', 'in_transit', 'out_for_delivery', 'failed_attempt', 'returned_to_store', 'delivered' ];
		$only_pickup   = [ 'ready_for_collection', 'collected' ];

		foreach ( ShipmentStatus::cases() as $status ) {
			self::assertSame( ! in_array( $status->value, $only_pickup, true ), $status->applies_to( 'delivery' ), $status->value );
			self::assertSame( ! in_array( $status->value, $only_pickup, true ), $status->applies_to( '' ), $status->value );
			self::assertSame( ! in_array( $status->value, $only_delivery, true ), $status->applies_to( 'store_pickup' ), $status->value );
		}
	}

	public function test_comparisons_use_machine_codes_not_labels(): void {
		self::assertSame( 'dispatched', ShipmentStatus::Dispatched->value );
		self::assertNotSame( ShipmentStatus::Dispatched->label(), ShipmentStatus::Dispatched->value );
		self::assertSame( ShipmentStatus::Dispatched, ShipmentStatus::tryFromMachineCode( 'dispatched' ) );
		self::assertNull( ShipmentStatus::tryFromMachineCode( 'Dispatched' ) );
		self::assertNull( ShipmentStatus::tryFromMachineCode( __( 'Dispatched', 'cetech-woocommerce-delivery-engine' ) ) );
		self::assertNull( ShipmentStatus::tryFromMachineCode( 'Awaiting fulfilment' ) );
	}

	public function test_labels_are_presentation_only(): void {
		foreach ( ShipmentStatus::cases() as $status ) {
			self::assertNotSame( $status->label(), $status->value );
			self::assertDoesNotMatchRegularExpression( '/\s/', $status->value );
		}
	}
}
