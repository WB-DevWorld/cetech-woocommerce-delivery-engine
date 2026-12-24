<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\Versioning;

use CetechDeliveryEngine\Core\Versioning\MigrationDiscovery;
use CetechDeliveryEngine\Core\Versioning\MigrationInterface;
use CetechDeliveryEngine\Core\Versioning\MigrationRunner;
use CetechDeliveryEngine\Core\Versioning\MigrationStatus;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use CetechDeliveryEngine\Tests\Support\UpgradingWpdb;
use PHPUnit\Framework\TestCase;

/**
 * A database upgrade that stops half way must finish on a later request, from every version.
 * The real migrations run on a real database; the options are test doubles.
 *
 * @group migration-recovery-real-db
 */
final class MigrationRecoveryRealDatabaseTest extends TestCase {

	private const PREFIX = 'recov_';
	private const TABLE  = self::PREFIX . 'delivery_engine_';

	private UpgradingWpdb $wpdb;

	protected function setUp(): void {
		parent::setUp();
		$connection = RealMysqliWpdb::try_connect();
		if ( null === $connection ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', dirname( __DIR__ ) . '/stubs/' );
		}
		$this->wpdb                        = new UpgradingWpdb( new RealMysqliWpdb( $connection->pdo(), self::PREFIX ) );
		$GLOBALS['wpdb']                   = $this->wpdb;
		$this->drop();
	}

	protected function tearDown(): void {
		if ( isset( $this->wpdb ) ) {
			$this->wpdb->refuse = '';
			$this->drop();
		}
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_every_upgrade_finishes_after_any_of_its_tables_was_refused(): void {
		$refused = [];
		foreach ( $this->migrations() as $migration ) {
			$version = $migration->get_version();
			$before  = $this->tables();
			$options = $GLOBALS['cetech_de_test_options'];
			$this->upgrade( $version );
			self::assertSame( $version, SchemaVersion::get(), $this->error() );
			$complete = $this->definitions();
			foreach ( array_diff( $this->tables(), $before ) as $table ) {
				$this->undo( $before, $options );
				$this->wpdb->refuse  = 'CREATE TABLE IF NOT EXISTS ' . $table . ' ';
				$this->wpdb->refused = 0;
				$this->upgrade( $version );
				self::assertSame( 1, $this->wpdb->refused );
				self::assertSame( (string) ( (int) $version - 1 ), SchemaVersion::get(), "{$table} is missing, so {$version} is not reached." );
				self::assertSame( 'failed', MigrationStatus::get()['status'] ?? null );

				$this->wpdb->refuse = '';
				$this->upgrade( $version );
				self::assertSame( $version, SchemaVersion::get(), "After {$table} was refused: " . $this->error() );
				self::assertSame( $complete, $this->definitions() );
				$refused[] = $table;
			}
		}
		self::assertSame( SchemaVersion::TARGET, SchemaVersion::get() );
		self::assertEqualsCanonicalizing( $this->tables(), $refused );
	}

	public function test_a_shop_already_stuck_between_3_and_4_continues_and_keeps_its_rows(): void {
		$this->upgrade( '3' );
		$this->add_rule( 11 );
		$this->wpdb->refuse = 'CREATE TABLE IF NOT EXISTS ' . self::TABLE . 'shipment_events ';
		$this->upgrade( '4' );
		$this->wpdb->refuse = '';
		self::assertContains( self::TABLE . 'shipments', $this->tables() );
		// What the versions before this repair wrote on every retry.
		MigrationStatus::record( [ 'migration_id' => '20260810160000_create_scoped_configuration_tables', 'from_version' => '3', 'to_version' => '3', 'reconciled' => true, 'status' => 'failed', 'error' => 'Schema v3 verification failed: unexpected shipment table created (shipments).' ] );

		$this->upgrade();
		self::assertSame( SchemaVersion::TARGET, SchemaVersion::get(), $this->error() );
		self::assertSame( 'success', MigrationStatus::get()['status'] );
		self::assertSame( '1', (string) $this->wpdb->get_var( 'SELECT COUNT(*) FROM `' . self::TABLE . 'product_delivery_rules`' ) );
	}

	public function test_a_lost_version_number_does_not_block_a_shop_that_has_every_table(): void {
		$this->upgrade();
		$tables                            = $this->definitions();
		$GLOBALS['cetech_de_test_options'] = [];
		$this->upgrade();
		self::assertSame( SchemaVersion::TARGET, SchemaVersion::get(), $this->error() );
		self::assertSame( $tables, $this->definitions() );
	}

	public function test_an_up_to_date_shop_is_not_touched(): void {
		$this->upgrade();
		$options = $GLOBALS['cetech_de_test_options'];
		$this->wpdb->clear_sql_log();
		$this->upgrade();
		self::assertSame( [], $this->wpdb->sql_log );
		self::assertSame( $options, $GLOBALS['cetech_de_test_options'] );
	}

	/** @return array<string, array{string, int}> */
	public static function interrupted_copies(): array {
		return [
			'the rules cannot be read'          => [ 'SELECT * FROM `' . self::TABLE . 'product_delivery_rules`', 0 ],
			'first setting of the first rule'   => [ 'INSERT INTO ' . self::TABLE . 'configuration_fields', 0 ],
			'half way through the second rule'  => [ 'INSERT INTO ' . self::TABLE . 'configuration_fields', 9 ],
			'delivery offers of the last rule'  => [ 'INSERT INTO ' . self::TABLE . 'configuration_collections', 1 ],
			'the copy cannot be saved'          => [ 'COMMIT', 0 ],
		];
	}

	/** @dataProvider interrupted_copies */
	public function test_an_interrupted_copy_of_product_rules_leaves_nothing_half_done( string $refuse, int $after ): void {
		$this->upgrade( '2' );
		$this->add_rule( 11 );
		$this->add_rule( 12 );
		$this->wpdb->refuse       = $refuse;
		$this->wpdb->refuse_after = $after;
		$this->upgrade( '3' );
		self::assertSame( 1, $this->wpdb->refused );
		self::assertSame( '2', SchemaVersion::get() );
		self::assertSame( [], $this->copied(), 'No rule is left behind for the retry to skip.' );

		$this->wpdb->refuse = '';
		$this->upgrade( '3' );
		self::assertSame( '3', SchemaVersion::get(), $this->error() );
		self::assertSame( [ '11' => '6 settings, 1 lists', '12' => '6 settings, 1 lists' ], $this->copied() );
	}

	/** @return list<MigrationInterface> */
	private function migrations( ?string $until = null ): array {
		return array_values( array_filter(
			MigrationDiscovery::discover( dirname( __DIR__, 3 ) . '/database/migrations', new Logger() ),
			static fn ( MigrationInterface $migration ): bool => null === $until || version_compare( $migration->get_version(), $until, '<=' )
		) );
	}

	/** One request: a fresh runner, as WordPress makes on every page load. */
	private function upgrade( ?string $until = null ): void {
		$runner = new MigrationRunner( new Logger() );
		$runner->set_migrations( $this->migrations( $until ) );
		$runner->run();
	}

	/**
	 * @param list<string>         $tables
	 * @param array<string, mixed> $options
	 */
	private function undo( array $tables, array $options ): void {
		foreach ( array_diff( $this->tables(), $tables ) as $table ) {
			$this->wpdb->query( "DROP TABLE `{$table}`" );
		}
		$GLOBALS['cetech_de_test_options'] = $options;
	}

	private function add_rule( int $product_id ): void {
		self::assertNotFalse( $this->wpdb->insert( self::TABLE . 'product_delivery_rules', [ 'target_type' => 'product', 'target_id' => $product_id, 'fulfilment_availability' => 'in_warehouse', 'fulfilment_choice' => 'delivery', 'delivery_offer_ids' => '[1,2]' ] ) );
	}

	/** @return array<string, string> */
	private function copied(): array {
		$rows = $this->wpdb->get_results( 'SELECT s.scope_id, (SELECT COUNT(*) FROM `' . self::TABLE . 'configuration_fields` f WHERE f.scope_row_id = s.id) AS settings, (SELECT COUNT(*) FROM `' . self::TABLE . 'configuration_collections` c WHERE c.scope_row_id = s.id) AS lists FROM `' . self::TABLE . "configuration_scopes` s WHERE s.scope_type = 'product' ORDER BY s.scope_id" );

		return array_column( array_map( static fn ( array $row ): array => [ $row['scope_id'], "{$row['settings']} settings, {$row['lists']} lists" ], $rows ), 1, 0 );
	}

	/** @return list<string> */
	private function tables(): array {
		return $this->wpdb->get_col( "SHOW TABLES LIKE '" . addcslashes( self::TABLE, '_' ) . "%'" );
	}

	/** @return array<string, string> */
	private function definitions(): array {
		$definitions = [];
		foreach ( $this->tables() as $table ) {
			$definitions[ $table ] = (string) preg_replace( '/ AUTO_INCREMENT=\d+/', '', (string) $this->wpdb->get_row( "SHOW CREATE TABLE `{$table}`" )['Create Table'] );
		}

		return $definitions;
	}

	private function error(): string {
		return (string) ( MigrationStatus::get()['error'] ?? '' );
	}

	private function drop(): void {
		$this->undo( [], [] );
	}
}
