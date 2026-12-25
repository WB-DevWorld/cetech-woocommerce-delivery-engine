<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\SearchData;

use CetechDeliveryEngine\Infrastructure\Persistence\CoverageSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;
use CetechDeliveryEngine\Integrations\SearchData\DeliverySettingsState;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Which saved settings make a kept answer for search engines out of date, on a real database.
 *
 * @group search-data-real-db
 */
final class DeliverySettingsStateRealDatabaseTest extends TestCase {

	private const PREFIX = 'sdata_';

	private const SHOP_TABLES = [ 'delivery_offers', 'destination_zones', 'destination_rules', 'logistics_profiles', 'suppliers', 'origins', 'pickup_locations', 'rate_cards', 'rate_card_rules', CoverageSchema::GROUPS_SUFFIX, CoverageSchema::POSTCODES_SUFFIX ];

	private RealMysqliWpdb $wpdb;

	protected function setUp(): void {
		parent::setUp();
		$connection = RealMysqliWpdb::try_connect();
		if ( null === $connection ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->wpdb      = new RealMysqliWpdb( $connection->pdo(), self::PREFIX );
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->drop();

		foreach ( self::SHOP_TABLES as $suffix ) {
			$this->run_sql( 'CREATE TABLE ' . TableNames::for( $suffix ) . ' (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, updated_at datetime NOT NULL) ENGINE=InnoDB' );
		}
		$this->run_sql( 'CREATE TABLE ' . TableNames::for( 'product_delivery_rules' ) . ' (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, target_type varchar(32) NOT NULL, target_id bigint unsigned NOT NULL, updated_at datetime NOT NULL, KEY target_lookup (target_type, target_id)) ENGINE=InnoDB' );
		$this->run_sql( 'CREATE TABLE ' . TableNames::for( 'configuration_scopes' ) . ' (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, scope_type varchar(32) NOT NULL, scope_id bigint unsigned NOT NULL, config_version bigint unsigned NOT NULL, updated_at datetime NOT NULL, KEY scope_identity (scope_type, scope_id)) ENGINE=InnoDB' );
	}

	protected function tearDown(): void {
		if ( isset( $this->wpdb ) ) {
			$this->drop();
		}
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_a_change_in_any_shop_table_counts(): void {
		$state = new DeliverySettingsState();
		$seen  = [ $state->read( 5, 0 ) ];

		foreach ( self::SHOP_TABLES as $suffix ) {
			$this->run_sql( 'INSERT INTO ' . TableNames::for( $suffix ) . " (updated_at) VALUES ('2026-12-25 10:00:00')" );
			$seen[] = $state->read( 5, 0 );
		}

		self::assertNotContains( null, $seen );
		self::assertCount( count( self::SHOP_TABLES ) + 1, array_unique( $seen ) );
	}

	public function test_only_settings_that_reach_the_product_count(): void {
		$state  = new DeliverySettingsState();
		$rules  = TableNames::for( 'product_delivery_rules' );
		$scopes = TableNames::for( 'configuration_scopes' );
		$before = $state->read( 5, 7 );

		$this->run_sql( "INSERT INTO {$rules} (target_type, target_id, updated_at) VALUES ('product', 6, '2026-12-25 10:00:00'), ('variation', 5, '2026-12-25 10:00:00')" );
		$this->run_sql( "INSERT INTO {$scopes} (scope_type, scope_id, config_version, updated_at) VALUES ('product', 7, 1, '2026-12-25 10:00:00')" );
		self::assertSame( $before, $state->read( 5, 7 ) );

		foreach ( [ [ 'product', 5 ], [ 'variation', 7 ], [ 'category', 3 ] ] as [ $type, $id ] ) {
			$this->run_sql( "INSERT INTO {$rules} (target_type, target_id, updated_at) VALUES ('{$type}', {$id}, '2026-12-25 10:00:00')" );
			$after = $state->read( 5, 7 );
			self::assertNotSame( $before, $after, $type );
			$before = $after;
		}

		foreach ( [ [ 'global', 0 ], [ 'product', 5 ], [ 'variation', 7 ] ] as [ $type, $id ] ) {
			$this->run_sql( "INSERT INTO {$scopes} (scope_type, scope_id, config_version, updated_at) VALUES ('{$type}', {$id}, 1, '2026-12-25 10:00:00')" );
			$after = $state->read( 5, 7 );
			self::assertNotSame( $before, $after, $type );
			$before = $after;
		}

		// Two saves within one second leave the same time behind; the version still moves.
		$this->run_sql( "UPDATE {$scopes} SET config_version = 2 WHERE scope_type = 'product' AND scope_id = 5" );
		self::assertNotSame( $before, $state->read( 5, 7 ) );
	}

	public function test_nothing_is_kept_when_a_table_cannot_be_read(): void {
		$this->run_sql( 'DROP TABLE ' . TableNames::for( 'suppliers' ) );

		self::assertNull( ( new DeliverySettingsState() )->read( 5, 0 ) );
	}

	private function run_sql( string $sql ): void {
		self::assertNotFalse( $this->wpdb->query( $sql ), $this->wpdb->last_error );
	}

	private function drop(): void {
		foreach ( [ ...self::SHOP_TABLES, 'product_delivery_rules', 'configuration_scopes' ] as $suffix ) {
			$this->wpdb->query( 'DROP TABLE IF EXISTS ' . TableNames::for( $suffix ) );
		}
	}
}
