<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\Shipments\ShipmentChangeCursor;
use CetechDeliveryEngine\Application\Api\Shipments\WpdbShipmentChangeFeed;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use CetechDeliveryEngine\Tests\Support\Rest\SqliteWpdb;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * The changed-since SQL, executed on SQLite: `updated_at, id` order, inclusive lower bound, keyset
 * after a cursor (ties on the same second resolved by id), offset paging and the count.
 */
#[RequiresPhpExtension( 'pdo_sqlite' )]
final class ShipmentChangeFeedTest extends RestTestCase {

	private SqliteWpdb $db;

	protected function setUp(): void {
		parent::setUp();
		$this->db = new SqliteWpdb();
		$this->db->exec( 'CREATE TABLE wp_delivery_engine_shipments ( id INTEGER PRIMARY KEY, updated_at TEXT NOT NULL, supplier_id INTEGER, internal_cost TEXT )' );
		foreach ( [
			[ 1, '2026-11-20 10:00:00' ],
			[ 2, '2026-11-20 09:00:00' ],
			[ 3, '2026-11-20 10:00:00' ],
			[ 4, '2026-11-21 08:00:00' ],
			[ 5, '2026-11-19 23:59:59' ],
		] as [ $id, $updated ] ) {
			$this->db->exec( "INSERT INTO wp_delivery_engine_shipments ( id, updated_at, supplier_id, internal_cost ) VALUES ( {$id}, '{$updated}', 5, '9.99' )" );
		}
		$GLOBALS['wpdb'] = $this->db;
	}

	public function test_positions_are_ordered_by_updated_at_then_id(): void {
		self::assertSame( [ 5, 2, 1, 3, 4 ], array_column( ( new WpdbShipmentChangeFeed() )->positions( null, null, 0, 10 ), 'id' ) );
	}

	public function test_changed_since_is_inclusive(): void {
		$feed = new WpdbShipmentChangeFeed();

		self::assertSame( [ 1, 3, 4 ], array_column( $feed->positions( '2026-11-20 10:00:00', null, 0, 10 ), 'id' ) );
		self::assertSame( 3, $feed->count( '2026-11-20 10:00:00' ) );
		self::assertSame( 5, $feed->count( null ) );
	}

	public function test_keyset_after_a_cursor_resolves_same_second_ties_by_id(): void {
		$feed = new WpdbShipmentChangeFeed();

		self::assertSame( [ 3, 4 ], array_column( $feed->positions( null, new ShipmentChangeCursor( '2026-11-20 10:00:00', 1 ), 99, 10 ), 'id' ), 'Offset is ignored with a cursor.' );
		self::assertSame( [ 4 ], array_column( $feed->positions( '2026-11-20 00:00:00', new ShipmentChangeCursor( '2026-11-20 10:00:00', 3 ), 0, 10 ), 'id' ) );
	}

	public function test_offset_paging_and_limit(): void {
		$feed = new WpdbShipmentChangeFeed();

		self::assertSame( [ 1, 3 ], array_column( $feed->positions( null, null, 2, 2 ), 'id' ) );
		self::assertSame( [ [ 'id' => 4, 'updated_at' => '2026-11-21 08:00:00' ] ], $feed->positions( null, null, 4, 2 ) );
	}

	public function test_only_id_and_updated_at_are_selected(): void {
		( new WpdbShipmentChangeFeed() )->positions( '2026-11-20 00:00:00', null, 0, 10 );

		self::assertStringStartsWith( 'SELECT `id`, `updated_at` FROM `wp_delivery_engine_shipments`', $this->db->queries[0] );
		self::assertStringNotContainsString( 'supplier', implode( ' ', $this->db->queries ) );
	}

	public function test_a_malformed_lower_bound_never_reaches_sql(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new WpdbShipmentChangeFeed() )->positions( "2026-11-20' OR 1=1 --", null, 0, 10 );
	}
}
