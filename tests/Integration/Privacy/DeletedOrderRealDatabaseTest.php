<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\Privacy;

use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Infrastructure\Persistence\ReturnSchema;
use CetechDeliveryEngine\Infrastructure\Privacy\WpdbDeliveryRecordStore;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\TestCase;

/**
 * What goes and what stays when an order is deleted for good. The tables hold only the columns that
 * matter here; scripts/qualification/personal-data-erase.php does the same on a real shop.
 *
 * @group deleted-order-real-db
 */
final class DeletedOrderRealDatabaseTest extends TestCase {

	private const PREFIX  = 'deleted_';
	private const TABLE   = self::PREFIX . 'delivery_engine_';
	private const GONE    = 7;
	private const PRESENT = 70;

	/** Each table and the rows that fill() gives one order. */
	private const ROWS = [ 'shipments' => 2, 'shipment_items' => 2, 'shipment_events' => 2, 'shipment_promises' => 2, 'rider_deliveries' => 1, 'returns' => 1, 'return_items' => 2, 'pickup_reservations' => 1 ];

	private RealMysqliWpdb $wpdb;

	protected function setUp(): void {
		parent::setUp();
		$connection = RealMysqliWpdb::try_connect();
		if ( null === $connection ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->wpdb                        = new RealMysqliWpdb( $connection->pdo(), self::PREFIX );
		$this->wpdb->posts                 = self::PREFIX . 'posts';
		$this->wpdb->options               = self::PREFIX . 'options';
		$GLOBALS['wpdb']                   = $this->wpdb;
		$GLOBALS['cetech_de_test_options'] = [ SchemaVersion::OPTION_NAME => ReturnSchema::VERSION ];
		$this->drop();
		$id = 'id bigint AUTO_INCREMENT PRIMARY KEY';
		foreach ( [
			$this->wpdb->posts                => 'ID bigint PRIMARY KEY',
			$this->wpdb->options              => 'option_id bigint AUTO_INCREMENT PRIMARY KEY, option_name varchar(191), option_value longtext',
			self::TABLE . 'shipments'         => 'id bigint PRIMARY KEY, order_id bigint, tracking_number varchar(20), tracking_url varchar(20), tracking_carrier_display varchar(20), public_note varchar(20), private_note varchar(20), eta_current varchar(20), eta_original varchar(20), updated_at datetime',
			self::TABLE . 'shipment_items'    => "{$id}, shipment_id bigint",
			self::TABLE . 'shipment_events'   => "{$id}, shipment_id bigint, public_note varchar(20), internal_note varchar(20)",
			self::TABLE . 'shipment_promises' => "{$id}, shipment_id bigint, order_id bigint",
			self::TABLE . 'rider_deliveries'  => "{$id}, shipment_id bigint, cash_collected decimal(18,6), handed_in_at datetime",
			self::TABLE . 'returns'           => 'id bigint PRIMARY KEY, order_id bigint, customer_note varchar(20), staff_note varchar(20), revision int, updated_at datetime',
			self::TABLE . 'return_items'      => "{$id}, return_id bigint",
			self::TABLE . 'pickup_reservations' => "{$id}, order_id bigint",
		] as $table => $columns ) {
			self::assertNotFalse( $this->wpdb->query( "CREATE TABLE `{$table}` ({$columns}) ENGINE=InnoDB" ), $this->wpdb->last_error );
		}
		$this->fill( self::GONE );
		$this->fill( self::PRESENT );
		$this->run_sql( "INSERT INTO `{$this->wpdb->posts}` VALUES (" . self::PRESENT . ')' );
	}

	protected function tearDown(): void {
		if ( isset( $this->wpdb ) ) {
			$this->drop();
		}
		$GLOBALS['cetech_de_test_options'] = [];
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_the_records_of_the_deleted_order_go_and_all_others_stay(): void {
		self::assertTrue( ( new WpdbDeliveryRecordStore() )->remove_deleted_order( self::GONE ) );

		self::assertSame( self::ROWS, $this->counts(), 'Only the other order is left, whole.' );
		self::assertSame( [ (string) self::PRESENT ], array_map( strval( ... ), $this->wpdb->get_col( 'SELECT DISTINCT order_id FROM `' . self::TABLE . 'shipments`' ) ) );
		self::assertTrue( ( new WpdbDeliveryRecordStore() )->remove_deleted_order( self::GONE ), 'Safe to repeat.' );
		self::assertSame( self::ROWS, $this->counts() );
	}

	public function test_an_order_that_still_exists_keeps_everything(): void {
		self::assertFalse( ( new WpdbDeliveryRecordStore() )->remove_deleted_order( self::PRESENT ) );
		self::assertSame( array_map( static fn ( int $rows ): int => 2 * $rows, self::ROWS ), $this->counts() );
		self::assertSame( '2', (string) $this->wpdb->get_var( 'SELECT COUNT(*) FROM `' . self::TABLE . 'shipments` WHERE tracking_number IS NOT NULL AND order_id = ' . self::PRESENT ) );
	}

	public function test_cash_that_a_rider_still_holds_keeps_the_records_without_the_customers_details(): void {
		$riders = self::TABLE . 'rider_deliveries';
		$this->run_sql( "UPDATE `{$riders}` SET cash_collected = 50, handed_in_at = NULL WHERE shipment_id = " . self::GONE );

		self::assertFalse( ( new WpdbDeliveryRecordStore() )->remove_deleted_order( self::GONE ) );
		self::assertSame( array_map( static fn ( int $rows ): int => 2 * $rows, self::ROWS ), $this->counts() );
		self::assertSame( '0', (string) $this->wpdb->get_var( 'SELECT COUNT(*) FROM `' . self::TABLE . 'shipments` WHERE tracking_number IS NOT NULL AND order_id = ' . self::GONE ) );

		$this->run_sql( "UPDATE `{$riders}` SET handed_in_at = '2026-12-26 10:00:00'" );
		self::assertTrue( ( new WpdbDeliveryRecordStore() )->remove_deleted_order( self::GONE ) );
		self::assertSame( self::ROWS, $this->counts() );
	}

	public function test_when_one_table_refuses_nothing_is_removed(): void {
		$this->run_sql( 'DROP TABLE `' . self::TABLE . 'shipment_promises`' );
		try {
			( new WpdbDeliveryRecordStore() )->remove_deleted_order( self::GONE );
			self::fail( 'The failure was hidden.' );
		} catch ( \RuntimeException ) {
			$expected = array_map( static fn ( int $rows ): int => 2 * $rows, self::ROWS );
			unset( $expected['shipment_promises'] );
			self::assertSame( $expected, $this->counts( array_keys( $expected ) ) );
		}
	}

	private function fill( int $order ): void {
		$second = $order + 1;
		$note   = "'n', 'n'";
		foreach ( [
			'shipments'           => "(id, order_id, tracking_number) VALUES ({$order}, {$order}, 'T'), ({$second}, {$order}, 'T')",
			'shipment_items'      => "(shipment_id) VALUES ({$order}), ({$second})",
			'shipment_events'     => "(shipment_id, public_note, internal_note) VALUES ({$order}, {$note}), ({$second}, {$note})",
			'shipment_promises'   => "(shipment_id, order_id) VALUES ({$order}, {$order}), ({$second}, {$order})",
			'rider_deliveries'    => "(shipment_id) VALUES ({$order})",
			'returns'             => "(id, order_id, customer_note, staff_note, revision) VALUES ({$order}, {$order}, {$note}, 1)",
			'return_items'        => "(return_id) VALUES ({$order}), ({$order})",
			'pickup_reservations' => "(order_id) VALUES ({$order})",
		] as $table => $values ) {
			$this->run_sql( 'INSERT INTO `' . self::TABLE . "{$table}` {$values}" );
		}
	}

	/**
	 * @param list<string>|null $tables
	 * @return array<string, int>
	 */
	private function counts( ?array $tables = null ): array {
		$out = [];
		foreach ( $tables ?? array_keys( self::ROWS ) as $table ) {
			$out[ $table ] = (int) $this->wpdb->get_var( 'SELECT COUNT(*) FROM `' . self::TABLE . "{$table}`" );
		}

		return $out;
	}

	private function run_sql( string $sql ): void {
		self::assertNotFalse( $this->wpdb->query( $sql ), $this->wpdb->last_error );
	}

	private function drop(): void {
		foreach ( [ $this->wpdb->posts, $this->wpdb->options, ...array_map( static fn ( string $name ): string => self::TABLE . $name, array_keys( self::ROWS ) ) ] as $table ) {
			$this->wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
	}
}
