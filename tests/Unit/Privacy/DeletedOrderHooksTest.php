<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Privacy;

use CetechDeliveryEngine\Application\Privacy\DeliveryRecordStore;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentCreationFailureStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Presentation\Privacy\DeletedOrderHooks;
use CetechDeliveryEngine\Support\Logger;
use PHPUnit\Framework\TestCase;

final class DeletedOrderHooksTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options'] = [
			CodAwaitingShipmentStore::INDEX_OPTION     => [ 6, 7 ],
			ShipmentCreationFailureStore::INDEX_OPTION => [ 7, 8 ],
			ShipmentOperationsIssueStore::INDEX_OPTION => [
				31 => [ 'order_id' => 7, 'codes' => [ 'refund_requires_review' ], 'updated_at' => 'x' ],
				32 => [ 'order_id' => 8, 'codes' => [ 'refund_requires_review' ], 'updated_at' => 'x' ],
			],
		];
	}

	protected function tearDown(): void {
		$GLOBALS['cetech_de_test_options'] = [];
		parent::tearDown();
	}

	public function test_a_deleted_order_leaves_every_list_of_open_work(): void {
		$this->hooks( true )->order_deleted( '7' );

		self::assertSame( [ [ 6 ], [ 8 ], [ 32 ] ], $this->lists() );
	}

	public function test_the_lists_stay_when_the_records_stay(): void {
		$this->hooks( false )->order_deleted( 7 );

		self::assertSame( [ [ 6, 7 ], [ 7, 8 ], [ 31, 32 ] ], $this->lists() );
	}

	public function test_a_failure_never_reaches_the_person_deleting(): void {
		$store = $this->createStub( DeliveryRecordStore::class );
		$store->method( 'remove_deleted_order' )->willThrowException( new \RuntimeException( 'database' ) );
		( new DeletedOrderHooks( $store, new Logger() ) )->order_deleted( 7 );

		self::assertSame( [ [ 6, 7 ], [ 7, 8 ], [ 31, 32 ] ], $this->lists() );
	}

	public function test_what_is_not_an_order_is_left_alone(): void {
		$store = $this->createMock( DeliveryRecordStore::class );
		$store->expects( self::never() )->method( 'remove_deleted_order' );
		$hooks = new DeletedOrderHooks( $store, new Logger() );
		$hooks->order_deleted( 0 );
		$hooks->order_deleted( null );
		$hooks->post_deleted( 7 );
		$hooks->post_deleted( 7, (object) [ 'post_type' => 'shop_order' ] );
	}

	private function hooks( bool $removed ): DeletedOrderHooks {
		$store = $this->createMock( DeliveryRecordStore::class );
		$store->expects( self::once() )->method( 'remove_deleted_order' )->with( 7 )->willReturn( $removed );

		return new DeletedOrderHooks( $store, new Logger() );
	}

	/** @return list<list<int>> */
	private function lists(): array {
		return [
			( new CodAwaitingShipmentStore() )->awaiting_order_ids(),
			( new ShipmentCreationFailureStore() )->failed_order_ids(),
			array_keys( ( new ShipmentOperationsIssueStore() )->all() ),
		];
	}
}
