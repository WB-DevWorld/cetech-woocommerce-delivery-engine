<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Privacy;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsEraser;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsRetention;
use CetechDeliveryEngine\Application\Privacy\DeliveryRecordStore;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Presentation\Privacy\PersonalDataHooks;
use CetechDeliveryEngine\Support\Logger;
use PHPUnit\Framework\TestCase;

final class PersonalDataHooksTest extends TestCase {

	public function test_the_export_adds_what_the_customer_may_see_and_nothing_empty(): void {
		$shipments = $this->createStub( ShipmentRepositoryInterface::class );
		$shipments->method( 'findByOrderId' )->willReturn( [
			Shipment::create( 7, 'g', ShipmentStatus::Delivered, 'in_warehouse', 'delivery', tracking_number: 'TRACK1', public_note: 'Left at the gate', private_note: 'Staff only' ),
			Shipment::create( 7, 'h', ShipmentStatus::Delivered, 'in_warehouse', 'delivery' ),
		] );
		$before = [ [ 'name' => 'Order Number', 'value' => '7' ] ];

		$after = $this->hooks( $shipments )->export_order( $before, new \WC_Order( [ 'id' => 7 ] ) );

		self::assertSame( [ '7', 'TRACK1', 'Left at the gate' ], array_column( $after, 'value' ) );
	}

	public function test_a_wrong_argument_from_another_plugin_changes_nothing(): void {
		$hooks = $this->hooks( $this->createStub( ShipmentRepositoryInterface::class ) );

		self::assertSame( 'x', $hooks->export_order( 'x', new \WC_Order( [ 'id' => 7 ] ) ) );
		self::assertSame( [], $hooks->export_order( [], false ) );
		self::assertSame( [ 'done' => true ], $hooks->erase_customer( [ 'done' => true ], null ) );
		$hooks->erase_order( false );
	}

	private function hooks( ShipmentRepositoryInterface $shipments ): PersonalDataHooks {
		$store = $this->createMock( DeliveryRecordStore::class );
		$store->expects( self::never() )->method( 'erase_order' );

		return new PersonalDataHooks( new DeliveryDetailsEraser( $store, new DeliveryDetailsRetention(), new Logger() ), $shipments, new OrderDeliverySnapshotReader() );
	}
}
