<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\Rider;

use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Infrastructure\Persistence\RiderSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbRiderStore;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Migration 15 and the riders' links, deliveries and cash on a real database.
 *
 * @group rider-real-db
 */
final class RiderStoreRealDatabaseTest extends TestCase {

	private const PREFIX = 'riders_';
	private const TABLE  = self::PREFIX . 'delivery_engine_';

	private RealMysqliWpdb $wpdb;

	private WpdbRiderStore $store;

	private int $kofi;

	private int $esi;

	protected function setUp(): void {
		parent::setUp();
		$connection = RealMysqliWpdb::try_connect();
		if ( null === $connection ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->wpdb                        = new RealMysqliWpdb( $connection->pdo(), self::PREFIX );
		$GLOBALS['wpdb']                   = $this->wpdb;
		$GLOBALS['cetech_de_test_options'] = [ SchemaVersion::OPTION_NAME => RiderSchema::VERSION ];
		$this->drop();
		foreach ( RiderSchema::create_table_statements( $this->wpdb->get_charset_collate(), self::TABLE ) as $sql ) {
			self::assertNotFalse( $this->wpdb->query( $sql ), $this->wpdb->last_error );
		}
		$this->store = new WpdbRiderStore();
		$this->kofi  = $this->store->add( 'Kofi – “K” 🛵', '024 000 0001' );
		$this->esi   = $this->store->add( 'Esi', '' );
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
		foreach ( RiderSchema::SUFFIXES as $suffix ) {
			$this->wpdb->query( 'DROP TABLE IF EXISTS `' . self::TABLE . $suffix . '`' );
		}
	}

	public function test_the_migration_check_accepts_the_tables_and_notices_a_missing_index(): void {
		$migration = require dirname( __DIR__, 3 ) . '/database/migrations/' . RiderSchema::MIGRATION_ID . '.php';
		self::assertSame( [ RiderSchema::MIGRATION_ID, '15' ], [ $migration->get_id(), $migration->get_version() ] );
		$migration->verify();
		$this->wpdb->query( 'ALTER TABLE `' . self::TABLE . 'rider_deliveries` DROP INDEX `shipment`' );
		$this->expectExceptionMessage( 'rider_deliveries is missing shipment' );
		$migration->verify();
	}

	public function test_riders_and_links_are_read_back_and_every_change_ends_the_earlier_link(): void {
		$until = new \DateTimeImmutable( '2026-12-26 09:00:00', new \DateTimeZone( 'Asia/Tokyo' ) );
		$this->store->renew_link( $this->kofi, $until );
		$rider = $this->store->rider( $this->kofi );
		self::assertSame( [ 'Kofi – “K” 🛵', '024 000 0001', true, 1, $until->getTimestamp() ], [ $rider?->name, $rider?->phone, $rider?->active, $rider?->link_version, $rider?->link_expires_at?->getTimestamp() ] );

		$this->store->renew_link( $this->kofi, null );
		self::assertSame( [ 2, null ], [ $this->store->rider( $this->kofi )?->link_version, $this->store->rider( $this->kofi )?->link_expires_at ] );
		$this->store->renew_link( $this->kofi, $until );
		$this->store->update( $this->kofi, 'Kofi', '', false );
		$rider = $this->store->rider( $this->kofi );
		self::assertSame( [ false, 4, null ], [ $rider?->active, $rider?->link_version, $rider?->link_expires_at ] );
		self::assertSame( [ 'Esi', 'Kofi' ], array_map( static fn ( object $row ): string => $row->name, $this->store->riders() ), 'Active riders come first.' );
		self::assertSame( 0, $this->store->rider( $this->esi )?->link_version );
		self::assertNull( $this->store->rider( 99 ) );
	}

	public function test_a_delivery_has_one_rider_and_keeps_them_once_cash_is_recorded(): void {
		self::assertTrue( $this->store->assign( 7, $this->kofi, 9 ) );
		self::assertTrue( $this->store->assign( 7, $this->esi, 9 ) );
		self::assertSame( [], $this->store->deliveries_of( $this->kofi, 10 ) );
		self::assertSame( [ 7 ], array_keys( $this->store->deliveries_of( $this->esi, 10 ) ) );

		self::assertFalse( $this->store->record_cash( 7, $this->kofi, 'GHS', '250.00', '250.00' ), 'Not Kofi’s.' );
		self::assertTrue( $this->store->record_cash( 7, $this->esi, 'GHS', '250.00', '0.00' ) );
		self::assertTrue( $this->store->record_cash( 7, $this->esi, 'GHS', '250.00', '0.00' ), 'A second tap.' );
		self::assertFalse( $this->store->assign( 7, $this->kofi, 9 ), 'Even 0 is a record.' );
		self::assertTrue( $this->store->assign( 7, $this->esi, 9 ) );
		self::assertFalse( $this->store->unassign( 7 ) );
		self::assertSame( [ 7 ], array_keys( $this->store->cash_held( $this->esi ) ) );

		$this->store->clear_cash( 7, $this->esi );
		self::assertNull( $this->store->delivery( 7 )?->cash_collected );
		self::assertTrue( $this->store->unassign( 7 ) );
		self::assertFalse( $this->store->unassign( 7 ) );
	}

	public function test_only_the_amount_staff_saw_is_received_and_then_it_is_closed(): void {
		foreach ( [ 1 => '100.50', 2 => '80.00' ] as $id => $amount ) {
			$this->store->assign( $id, $this->kofi, 9 );
			$this->store->record_cash( $id, $this->kofi, 'GHS', '100.50', $amount );
		}
		self::assertFalse( $this->store->correct_cash( 2, $this->esi, '90.00' ) );
		self::assertTrue( $this->store->correct_cash( 2, $this->kofi, '90.00' ) );
		self::assertSame( 0, $this->store->hand_in( $this->esi, [ 1 => '100.50' ], 9 ) );
		self::assertSame( 1, $this->store->hand_in( $this->kofi, [ 1 => '100.500000', 2 => '80.00' ], 9 ) );
		self::assertSame( [ 2 ], array_keys( $this->store->cash_held( $this->kofi ) ) );

		self::assertNotNull( $this->store->delivery( 1 )?->handed_in_at );
		self::assertFalse( $this->store->record_cash( 1, $this->kofi, 'GHS', '100.50', '5.00' ) );
		self::assertFalse( $this->store->correct_cash( 1, $this->kofi, '5.00' ) );
		$this->store->clear_cash( 1, $this->kofi );
		self::assertSame( 100.5, (float) $this->store->delivery( 1 )?->cash_collected );
	}

	public function test_a_failed_write_is_reported(): void {
		$this->wpdb->query( 'DROP TABLE `' . self::TABLE . 'rider_deliveries`' );
		$this->expectException( \RuntimeException::class );
		$this->store->assign( 1, $this->kofi, 9 );
	}
}
