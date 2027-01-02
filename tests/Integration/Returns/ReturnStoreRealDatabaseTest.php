<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\Returns;

use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ItemCondition;
use CetechDeliveryEngine\Domain\Returns\ReturnItem;
use CetechDeliveryEngine\Domain\Returns\ReturnMethod;
use CetechDeliveryEngine\Domain\Returns\ReturnOutcome;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Infrastructure\Persistence\ReturnSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbReturnStore;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Migration 16 and the returns with their items on a real database.
 *
 * @group returns-real-db
 */
final class ReturnStoreRealDatabaseTest extends TestCase {

	private const PREFIX = 'returns_';
	private const TABLE  = self::PREFIX . 'delivery_engine_';

	private RealMysqliWpdb $wpdb;

	private WpdbReturnStore $store;

	protected function setUp(): void {
		parent::setUp();
		$connection = RealMysqliWpdb::try_connect();
		if ( null === $connection ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->wpdb                        = new RealMysqliWpdb( $connection->pdo(), self::PREFIX );
		$GLOBALS['wpdb']                   = $this->wpdb;
		$GLOBALS['cetech_de_test_options'] = [ SchemaVersion::OPTION_NAME => ReturnSchema::VERSION ];
		$this->drop();
		foreach ( ReturnSchema::create_table_statements( $this->wpdb->get_charset_collate(), self::TABLE ) as $sql ) {
			self::assertNotFalse( $this->wpdb->query( $sql ), $this->wpdb->last_error );
		}
		// The store only locks the shipment's row.
		$this->wpdb->query( 'CREATE TABLE `' . self::TABLE . 'shipments` (id bigint unsigned NOT NULL PRIMARY KEY) ENGINE=InnoDB' );
		$this->wpdb->query( 'INSERT INTO `' . self::TABLE . 'shipments` VALUES (5)' );
		$this->store = new WpdbReturnStore();
	}

	protected function tearDown(): void {
		if ( isset( $this->wpdb ) ) {
			$this->drop();
		}
		$GLOBALS['cetech_de_test_options'] = [];
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function drop(): void {
		foreach ( [ ...ReturnSchema::SUFFIXES, 'shipments' ] as $suffix ) {
			$this->wpdb->query( 'DROP TABLE IF EXISTS `' . self::TABLE . $suffix . '`' );
		}
	}

	private function draft( ReturnItem ...$items ): GoodsReturn {
		return new GoodsReturn( 0, 7, 5, 1, ReturnStatus::Expected, ReturnReason::Damaged, ReturnMethod::ShopCollects, ReturnPayer::Undecided, null, null, 'Lundi – “ok” 📦', '', 9, '2026-12-25 09:00:00', null, null, $items );
	}

	/** @param array<string, mixed> $changes */
	private function changed( int $id, array $changes ): GoodsReturn {
		$return = $this->store->find( $id );
		self::assertNotNull( $return );

		return new GoodsReturn( ...array_merge( get_object_vars( $return ), $changes ) );
	}

	public function test_the_migration_check_accepts_the_tables_and_notices_a_missing_index(): void {
		$migration = require dirname( __DIR__, 3 ) . '/database/migrations/' . ReturnSchema::MIGRATION_ID . '.php';
		self::assertSame( [ ReturnSchema::MIGRATION_ID, '16' ], [ $migration->get_id(), $migration->get_version() ] );
		$migration->verify();
		$this->wpdb->query( 'ALTER TABLE `' . self::TABLE . 'return_items` DROP INDEX `return_line`' );
		$this->expectExceptionMessage( 'return_items is missing return_line' );
		$migration->verify();
	}

	public function test_a_return_is_read_back_as_it_was_saved(): void {
		$draft = $this->draft( new ReturnItem( 71, 'Drill – “X” 🔧', 2 ), new ReturnItem( 72, 'Ladder', 1 ) );
		$id    = $this->store->add( $draft, [ 71 => 2, 72 => 1 ] );
		self::assertNotNull( $id );
		self::assertEquals( new GoodsReturn( ...array_merge( get_object_vars( $draft ), [ 'id' => $id, 'reason_key' => 'damaged', 'method_key' => 'shop_collects' ] ) ), $this->store->find( $id ) );

		$items = [ new ReturnItem( 71, 'Drill – “X” 🔧', 2, 1, ItemCondition::Used ), new ReturnItem( 72, 'Ladder', 1, 0 ) ];
		$done  = $this->changed( $id, [ 'status' => ReturnStatus::Completed, 'payer' => ReturnPayer::Shop, 'outcome' => ReturnOutcome::Refunded, 'refund_id' => 55, 'customer_note' => '', 'staff_note' => "O'Neil 100%", 'received_at' => '2026-12-26 10:00:00', 'closed_at' => '2026-12-27 10:00:00', 'items' => $items ] );
		self::assertTrue( $this->store->save( $done ) );
		self::assertEquals( new GoodsReturn( ...array_merge( get_object_vars( $done ), [ 'revision' => 2 ] ) ), $this->store->find( $id ) );

		self::assertSame( [ [ $id ], [ $id ], [ $id ], [], [] ], array_map( static fn ( array $rows ): array => array_column( $rows, 'id' ), [ $this->store->for_order( 7 ), $this->store->for_shipment( 5 ), $this->store->with_status( [ ReturnStatus::Completed ], 5 ), $this->store->with_status( ReturnStatus::open(), 5 ), $this->store->for_order( 8 ) ] ) );
		self::assertNull( $this->store->find( 99 ) );
	}

	public function test_an_entry_of_the_shops_own_list_is_kept_and_an_unknown_one_can_still_be_read(): void {
		$draft = $this->draft( new ReturnItem( 71, 'Drill', 1 ) );
		$id    = (int) $this->store->add( new GoodsReturn( ...array_merge( get_object_vars( $draft ), [ 'reason_key' => 'own_123456', 'method_key' => 'own_2' ] ) ), [ 71 => 1 ] );
		$read  = $this->store->find( $id );
		self::assertSame( [ 'own_123456', 'own_2', ReturnReason::Other, ReturnMethod::Undelivered ], [ $read?->reason_key, $read?->method_key, $read?->reason, $read?->method ] );
	}

	public function test_only_the_newest_page_can_save(): void {
		$id    = (int) $this->store->add( $this->draft( new ReturnItem( 71, 'Drill', 1 ) ), [ 71 => 1 ] );
		$first = $this->changed( $id, [ 'status' => ReturnStatus::OnTheWay ] );
		$other = $this->changed( $id, [ 'status' => ReturnStatus::Cancelled, 'items' => [ new ReturnItem( 71, 'Drill', 1, 1, ItemCondition::Good ) ] ] );
		self::assertTrue( $this->store->save( $first ) );
		self::assertFalse( $this->store->save( $other ) );
		self::assertSame( [ ReturnStatus::OnTheWay, null ], [ $this->store->find( $id )?->status, $this->store->find( $id )?->items[0]->received ] );
	}

	public function test_never_more_comes_back_than_was_sent(): void {
		self::assertNull( $this->store->add( $this->draft( new ReturnItem( 71, 'Drill', 3 ) ), [ 71 => 2 ] ) );
		self::assertNull( $this->store->add( $this->draft( new ReturnItem( 73, 'Saw', 1 ) ), [ 71 => 2 ] ) );
		$id = (int) $this->store->add( $this->draft( new ReturnItem( 71, 'Drill', 2 ) ), [ 71 => 2 ] );
		self::assertNull( $this->store->add( $this->draft( new ReturnItem( 71, 'Drill', 1 ) ), [ 71 => 2 ] ) );
		self::assertCount( 1, $this->store->for_order( 7 ), 'A refused return leaves nothing behind.' );

		$this->store->save( $this->changed( $id, [ 'items' => [ new ReturnItem( 71, 'Drill', 2, 1, ItemCondition::Good ) ] ] ) );
		self::assertNotNull( $second = $this->store->add( $this->draft( new ReturnItem( 71, 'Drill', 1 ) ), [ 71 => 2 ] ) );
		$this->store->save( $this->changed( $second, [ 'status' => ReturnStatus::Cancelled ] ) );
		self::assertNotNull( $this->store->add( $this->draft( new ReturnItem( 71, 'Drill', 1 ) ), [ 71 => 2 ] ) );
	}

	public function test_an_arrival_taken_back_needs_room_again(): void {
		$first   = (int) $this->store->add( $this->draft( new ReturnItem( 71, 'Drill', 3 ) ), [ 71 => 3 ] );
		$waiting = [ 'status' => ReturnStatus::Expected, 'items' => [ new ReturnItem( 71, 'Drill', 3 ) ] ];
		$this->store->save( $this->changed( $first, [ 'status' => ReturnStatus::Received, 'items' => [ new ReturnItem( 71, 'Drill', 3, 1, ItemCondition::Good ) ] ] ) );
		$second = (int) $this->store->add( $this->draft( new ReturnItem( 71, 'Drill', 2 ) ), [ 71 => 3 ] );
		self::assertFalse( $this->store->save( $this->changed( $first, $waiting ), [ 71 => 3 ] ) );
		self::assertSame( [ ReturnStatus::Received, 1, 2 ], [ $this->store->find( $first )?->status, $this->store->find( $first )?->items[0]->received, $this->store->find( $first )?->revision ] );

		$this->store->save( $this->changed( $second, [ 'status' => ReturnStatus::Cancelled ] ) );
		self::assertTrue( $this->store->save( $this->changed( $first, $waiting ), [ 71 => 3 ] ) );
		self::assertNull( $this->store->find( $first )?->items[0]->received );
	}

	public function test_a_failed_write_is_reported_and_leaves_no_half_return(): void {
		$this->wpdb->query( 'ALTER TABLE `' . self::TABLE . 'return_items` DROP COLUMN `product_name`' );
		try {
			$this->store->add( $this->draft( new ReturnItem( 71, 'Drill', 1 ) ), [ 71 => 1 ] );
			self::fail( 'The failure was hidden.' );
		} catch ( \RuntimeException ) {
			self::assertSame( '0', (string) $this->wpdb->get_var( 'SELECT COUNT(*) FROM `' . self::TABLE . 'returns`' ) );
		}
	}

	public function test_a_request_waits_alone_and_keeps_the_way_back_that_staff_choose(): void {
		$request = new GoodsReturn( ...array_merge( get_object_vars( $this->draft( new ReturnItem( 11, 'Drill', 1 ) ) ), [ 'status' => ReturnStatus::Requested, 'created_by' => null, 'method_key' => GoodsReturn::NOT_AGREED ] ) );
		$id      = (int) $this->store->add( $request, [ 11 => 3 ] );
		$saved   = $this->store->find( $id );
		self::assertSame( [ ReturnStatus::Requested, GoodsReturn::NOT_AGREED, true ], [ $saved?->status, $saved?->method_key, $saved?->is_from_customer() ] );
		self::assertNull( $this->store->add( $request, [ 11 => 3 ] ), 'One question at a time.' );
		$other = $this->store->add( $this->draft( new ReturnItem( 11, 'Drill', 1 ) ), [ 11 => 3 ] );
		self::assertNotNull( $other, 'Staff may still record one.' );
		$ids = fn ( ReturnStatus ...$statuses ): array => array_column( $this->store->with_status( $statuses, 5 ), 'id' );
		self::assertSame( [ [ $id ], [ $other ], [ $id, $other ] ], [ $ids( ReturnStatus::Requested ), $ids( ReturnStatus::Expected ), $ids( ...ReturnStatus::open() ) ] );
		self::assertSame( 'expected', $this->wpdb->get_var( 'SELECT status FROM `' . self::TABLE . 'returns` WHERE id = ' . $id ), 'A version before dev.64 must be able to read it.' );
		self::assertTrue( $this->store->save( $this->changed( $id, [ 'status' => ReturnStatus::Expected, 'method' => ReturnMethod::CustomerBrings, 'method_key' => 'customer_brings' ] ) ) );
		self::assertSame( [ ReturnStatus::Expected, ReturnMethod::CustomerBrings, 'customer_brings' ], [ $this->store->find( $id )?->status, $this->store->find( $id )?->method, $this->store->find( $id )?->method_key ] );
	}
}
