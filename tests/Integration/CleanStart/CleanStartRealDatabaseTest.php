<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\CleanStart;

use CetechDeliveryEngine\Application\CleanStart\CleanStartService;
use CetechDeliveryEngine\Application\CleanStart\CleanStartSite;
use CetechDeliveryEngine\Domain\CleanStart\CleanStartPolicy;
use CetechDeliveryEngine\Domain\CleanStart\CleanStartRefused;
use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartBackup;
use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartStore;
use CetechDeliveryEngine\Infrastructure\CleanStart\LocationFiles;
use CetechDeliveryEngine\Infrastructure\Persistence as Tables;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;
use CetechDeliveryEngine\Integrations\CleanStart\CleanStartCheckoutHold;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The clean start on a real database with every plugin table filled: what goes, what stays, and that
 * a failure at any point leaves everything as it was (issue #50).
 *
 * @group clean-start-real-db
 */
final class CleanStartRealDatabaseTest extends TestCase {

	private const PREFIX = 'cleanst_';

	private const CHARSET = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';

	private RealMysqliWpdb $wpdb;

	private string $folder;

	private CleanStartStore $store;

	private CleanStartBackup $backup;

	/** @var array<string, bool> Answers of the fake site. */
	private array $site = [];

	/** @var list<array<string, mixed>> What the service told WordPress to forget. */
	private array $forgotten = [];

	protected function setUp(): void {
		parent::setUp();
		$connection = RealMysqliWpdb::try_connect();
		if ( null === $connection ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->wpdb      = new RealMysqliWpdb( $connection->pdo(), self::PREFIX );
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->folder    = sys_get_temp_dir() . '/cetech-de-clean-start-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->folder . '/geography', 0700, true );
		file_put_contents( $this->folder . '/geography/GH.txt', "1\tExample town\n" );
		$this->drop_tables();
		$this->create_tables();
		$this->fill();
		$this->store  = new CleanStartStore();
		$this->backup = new CleanStartBackup( $this->folder . '/clean-start' );
	}

	protected function tearDown(): void {
		if ( isset( $this->wpdb ) ) {
			$this->drop_tables();
			foreach ( [ 'geography', 'clean-start' ] as $name ) {
				foreach ( glob( $this->folder . '/' . $name . '/{,.}[!.]*', GLOB_BRACE ) ?: [] as $file ) {
					unlink( $file );
				}
				@rmdir( $this->folder . '/' . $name );
			}
			rmdir( $this->folder );
		}
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_it_empties_the_plugin_and_leaves_everything_else_byte_for_byte(): void {
		foreach ( CleanStartPolicy::CLEARED_TABLES as $suffix ) {
			self::assertGreaterThan( 0, $this->rows_in( TableNames::for( $suffix ) ), $suffix . ' must hold a row, or this test proves nothing.' );
		}
		$plan = $this->service()->preflight();
		self::assertSame( [], $plan['blockers'] );
		self::assertSame( 2, $plan['open_orders'], 'The processing order and the old-style pending one, not the completed one or the one without our data.' );
		$stays = $this->everything_that_stays();

		$receipt = $this->run_it();

		self::assertSame( $stays, $this->everything_that_stays() );
		self::assertSame( "1\tExample town\n", file_get_contents( $this->folder . '/geography/GH.txt' ) );
		foreach ( CleanStartPolicy::CLEARED_TABLES as $suffix ) {
			self::assertSame( 'configuration_scopes' === $suffix ? 1 : 0, $this->rows_in( TableNames::for( $suffix ) ), $suffix );
		}
		$scope = $this->wpdb->get_results( 'SELECT scope_type, scope_id, slice_key, status, config_version FROM `' . TableNames::for( 'configuration_scopes' ) . '`' )[0];
		self::assertSame( [ 'global', '0', '', 'active', '1' ], array_map( strval( ... ), array_values( $scope ) ) );
		self::assertSame( '1', $this->option( 'cetech_de_global_configuration_version' ) );
		self::assertSame( [], $this->store->leftovers() );
		self::assertNull( $this->option( 'cetech_de_contact_number' ) );
		self::assertNull( $this->option( 'cetech_de_api_req_example' ) );

		self::assertSame( [ 'done', [], true, 7, 2 ], [ $receipt['result'], $receipt['leftovers'], $receipt['kept_intact'], $receipt['user_id'], $receipt['open_orders'] ] );
		self::assertSame( [ 1, 1, 1 ], [ $receipt['removed']['sessions'], $receipt['removed']['saved_carts'], $receipt['removed']['shipments'] ] );
		self::assertSame( 'GH', $receipt['packs'][0]['country_code'] );
		self::assertEquals( [ $receipt ], $this->store->receipts() );
		self::assertSame( [ 11, 12, 31 ], $this->sorted( $this->forgotten[0]['orders'] ) );
		self::assertSame( [ 41 ], $this->forgotten[0]['items'] );
	}

	public function test_the_backup_holds_every_removed_row_exactly_but_no_sessions(): void {
		$before = [];
		foreach ( CleanStartPolicy::CLEARED_TABLES as $suffix ) {
			$before[ $suffix ] = $this->wpdb->get_results( 'SELECT * FROM `' . TableNames::for( $suffix ) . '`' );
		}
		$receipt = $this->run_it();
		$stored  = [];
		foreach ( $this->backup->lines( $receipt['backup']['file'], $receipt['backup']['key'] ) as $line ) {
			if ( isset( $line['t'] ) ) {
				$stored[ $line['t'] ][] = $line['row'];
			}
		}
		self::assertEquals( $before, array_intersect_key( $stored, $before ) );
		self::assertSame( "\xff\xfe raw", $stored['orders_meta'][0]['meta_value'], 'Bytes that are not text come back exactly.' );
		self::assertArrayNotHasKey( 'sessions', $stored );
		self::assertArrayNotHasKey( 'saved_carts', $stored );
		$plain = implode( '', iterator_to_array( $this->backup->decrypted( $receipt['backup']['file'], $receipt['backup']['key'] ), false ) );
		self::assertSame( [ hash( 'sha256', $plain ), strlen( $plain ) ], [ $receipt['backup']['sha256'], $receipt['backup']['bytes'] ] );
	}

	public function test_it_can_be_repeated_and_ids_are_never_used_again(): void {
		$first = $this->run_it();
		$again = $this->run_it( 0 );
		self::assertNotSame( $first['run_id'], $again['run_id'] );
		self::assertSame( [ [], true ], [ $again['leftovers'], $again['kept_intact'] ] );
		self::assertSame( 1, $this->rows_in( TableNames::for( 'configuration_scopes' ) ) );
		self::assertCount( 2, $this->store->receipts() );
		self::assertNotNull( $this->backup->path( $first['backup']['file'] ), 'The first backup is still there.' );

		$this->fill_table( TableNames::for( 'shipments' ) );
		self::assertGreaterThan( 1, (int) $this->wpdb->get_var( 'SELECT id FROM `' . TableNames::for( 'shipments' ) . '`' ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function failures(): array {
		return [
			'a delete is refused'                => [ 'delete', 'failed' ],
			'the empty scope cannot be written'  => [ 'scope', 'failed' ],
			'the receipt cannot be written'      => [ 'receipt', 'failed' ],
			'a location changes on the way'      => [ 'location', 'kept_data_changed' ],
			'an order is paid on the way'        => [ 'order', 'order_arrived' ],
			'a row appears after the copy'       => [ 'late_row', 'data_changed' ],
			'the connection drops and comes back' => [ 'reconnect', 'data_changed' ],
			'the commit is refused'              => [ 'commit', 'failed' ],
		];
	}

	/** @dataProvider failures */
	public function test_a_failure_at_any_point_leaves_everything_as_it_was( string $where, string $reason ): void {
		$all = $this->every_row();
		$this->break_at( $where );
		try {
			$this->run_it();
			self::fail( 'It went on after a failure.' );
		} catch ( CleanStartRefused $refused ) {
			self::assertSame( [ $reason ], $refused->reasons, $refused->getMessage() );
		}
		$this->drop_triggers();
		$GLOBALS['wpdb'] = $this->wpdb;
		self::assertSame( $all, $this->every_row() );
		self::assertSame( [], glob( $this->folder . '/clean-start/*.ndjson*' ), 'No copy of customer data stays behind.' );
		if ( 'receipt' !== $where ) {
			self::assertSame( [ 'failed' ], array_column( $this->store->receipts(), 'result' ) );
		}
	}

	public function test_a_lost_answer_to_the_commit_is_not_reported_as_a_failure(): void {
		$this->remember_connection();
		$this->wpdb->lose_next_commit_ack = true;
		$receipt = $this->run_it();
		self::assertSame( [ 'done', [], true ], [ $receipt['result'], $receipt['leftovers'], $receipt['kept_intact'] ] );
		self::assertSame( 0, $this->rows_in( TableNames::for( 'shipments' ) ) );
		self::assertNotNull( $this->backup->path( $receipt['backup']['file'] ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function blockers(): array {
		$engine = self::PREFIX . 'delivery_engine_';

		return [
			'locations still installing' => [ "UPDATE `{$engine}geography_packs` SET status = 'importing'", 'locations_importing' ],
			'bulk job at work'           => [ "UPDATE `{$engine}bulk_jobs` SET status = 'running'", 'bulk_running' ],
			'an order placed just now'  => [ 'UPDATE `' . self::PREFIX . 'wc_orders` SET date_updated_gmt = UTC_TIMESTAMP() WHERE id = 13', 'recent_order' ],
			'a table is missing'         => [ "DROP TABLE `{$engine}bulk_recipes`", 'database_not_current' ],
			'a table without rollback'   => [ 'ALTER TABLE `' . self::PREFIX . 'postmeta` ENGINE = MyISAM', 'no_rollback' ],
		];
	}

	/** @dataProvider blockers */
	public function test_it_does_not_start_while_something_is_in_the_way( string $sql, string $reason ): void {
		self::assertNotFalse( $this->wpdb->query( $sql ), $this->wpdb->last_error );
		$this->assert_refused( [ $reason ] );
	}

	public function test_it_does_not_start_when_wordpress_says_no_or_the_answers_are_wrong(): void {
		foreach ( [ 'is_network' => 'network', 'bulk_worker_is_running' => 'bulk_running', 'coverage_update_is_running' => 'update_running', 'event_worker_is_running' => 'events_running', 'database_is_old' => 'database_not_current' ] as $answer => $reason ) {
			$this->site = [ $answer => true ];
			$this->assert_refused( [ $reason ] );
		}
		$this->site = [];
		$this->assert_refused( [ 'open_orders' ], accepted: 1 );
		$this->assert_refused( [ 'mode' ], mode: 'everything' );
		$this->assert_refused( [ 'confirmation' ], confirmation: 'clean start' );
	}

	public function test_only_one_run_at_a_time(): void {
		$name  = ( new \ReflectionMethod( CleanStartStore::class, 'lock_name' ) )->invoke( $this->store );
		$other = RealMysqliWpdb::try_connect();
		self::assertNotNull( $other );
		self::assertSame( '1', (string) $other->get_var( "SELECT GET_LOCK('{$name}', 0)" ) );
		$this->assert_refused( [ 'already_running' ] );
		$other->get_var( "SELECT RELEASE_LOCK('{$name}')" );
		self::assertSame( 'done', $this->run_it()['result'] );
	}

	public function test_a_checkout_that_is_only_being_filled_in_does_not_stop_it(): void {
		$this->wpdb->query( 'UPDATE `' . self::PREFIX . "wc_orders` SET date_updated_gmt = UTC_TIMESTAMP(), status = 'wc-checkout-draft' WHERE id = 13" );
		self::assertSame( 'done', $this->run_it()['result'] );
	}

	/** While our rows are being deleted, another customer's connection saves an order, a cart and a delivery detail. */
	public function test_others_are_not_kept_waiting_and_what_they_save_is_noticed(): void {
		$other = RealMysqliWpdb::try_connect();
		self::assertNotNull( $other );
		$other->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
		$engine = self::PREFIX . 'delivery_engine_';
		$this->wpdb->query( 'INSERT INTO `' . self::PREFIX . "options` (option_name, option_value) VALUES ('_transient_cetech_de_geo_rl_example', '1')" );
		foreach ( [
			[ 'UPDATE `' . self::PREFIX . 'wc_orders` SET total_amount = 6 WHERE id = 13', null ],
			[ 'UPDATE `' . self::PREFIX . "woocommerce_sessions` SET session_expiry = session_expiry + 1 WHERE session_value LIKE '%keep%'", null ],
			[ 'DELETE FROM `' . self::PREFIX . "options` WHERE option_name = '_transient_cetech_de_geo_rl_example'", null ],
			[ "INSERT INTO `{$engine}suppliers` (internal_code, internal_name) VALUES ('other', 'other')", 'not_empty' ],
		] as [ $sql, $reason ] ) {
			$service = $this->service();
			$saved   = null;
			$GLOBALS['wpdb'] = new class( $this->wpdb, static function () use ( $other, $sql, &$saved ): void { $saved = $other->query( $sql ); } ) {
				public string $prefix;
				public string $options;
				public string $posts;
				public string $postmeta;
				public string $last_error = '';
				public function __construct( private RealMysqliWpdb $inner, private \Closure $meanwhile ) {
					[ $this->prefix, $this->options, $this->posts, $this->postmeta ] = [ $inner->prefix, $inner->prefix . 'options', $inner->prefix . 'posts', $inner->prefix . 'postmeta' ];
				}
				public function __call( string $name, array $arguments ): mixed {
					if ( 'query' === $name && str_starts_with( (string) $arguments[0], 'INSERT INTO `' . $this->prefix . 'delivery_engine_configuration_scopes`' ) ) {
						( $this->meanwhile )();
					}
					$out              = $this->inner->$name( ...$arguments );
					$this->last_error = $this->inner->last_error;

					return $out;
				}
			};
			try {
				$result = [ $service->run( CleanStartPolicy::MODE, CleanStartPolicy::CONFIRMATION, 2, 7 )['result'] ];
			} catch ( CleanStartRefused $refused ) {
				$result = $refused->reasons;
			}
			$GLOBALS['wpdb'] = $this->wpdb;
			self::assertSame( 1, $saved, $sql . ' ' . $other->last_error );
			self::assertSame( [ $reason ?? 'done' ], $result, $sql );
		}
		self::assertSame( 1, $this->rows_in( TableNames::for( 'suppliers' ) ), 'What the other connection saved is still there.' );
	}

	public function test_deleting_a_backup_also_forgets_its_key(): void {
		$first = $this->run_it();
		$this->run_it( 0 );
		self::assertTrue( $this->service()->delete_backup( $first['backup']['file'] ) );
		$receipts = $this->store->receipts();
		self::assertSame( $first['run_id'], $receipts[0]['run_id'], 'The order of the receipts stays.' );
		self::assertArrayNotHasKey( 'key', $receipts[0]['backup'] );
		self::assertArrayHasKey( 'key', $receipts[1]['backup'] );
		self::assertFalse( $this->service()->delete_backup( $first['backup']['file'] ) );
	}

	public function test_checkout_is_closed_only_while_it_runs(): void {
		$other = RealMysqliWpdb::try_connect();
		self::assertNotNull( $other );
		require_once dirname( __DIR__, 2 ) . '/Support/Rest/wordpress-rest-stubs.php';
		$name = ( new \ReflectionMethod( CleanStartStore::class, 'lock_name' ) )->invoke( $this->store );
		$hold = new CleanStartCheckoutHold( $this->store );
		foreach ( [ true, false ] as $running ) {
			$other->get_var( $running ? "SELECT GET_LOCK('{$name}', 0)" : "SELECT RELEASE_LOCK('{$name}')" );
			$errors = new \WP_Error();
			$hold->classic( [], $errors );
			self::assertSame( $running, 'cetech_de_clean_start' === $errors->get_error_code() );
			try {
				$hold->store_api();
				self::assertFalse( $running );
			} catch ( \Exception $refused ) {
				self::assertTrue( $running, $refused->getMessage() );
			}
		}
	}

	private function run_it( int $accepted = 2 ): array {
		return $this->service()->run( CleanStartPolicy::MODE, CleanStartPolicy::CONFIRMATION, $accepted, 7 );
	}

	/** @param list<string> $reasons */
	private function assert_refused( array $reasons, int $accepted = 2, string $mode = CleanStartPolicy::MODE, string $confirmation = CleanStartPolicy::CONFIRMATION ): void {
		$rows = $this->every_row();
		try {
			$this->service()->run( $mode, $confirmation, $accepted, 7 );
			self::fail( 'It started although it should not.' );
		} catch ( CleanStartRefused $refused ) {
			self::assertSame( $reasons, $refused->reasons );
		}
		self::assertSame( $rows, $this->every_row() );
	}

	private function service(): CleanStartService {
		$site = $this->createStub( CleanStartSite::class );
		$site->method( 'is_network' )->willReturn( $this->site['is_network'] ?? false );
		$site->method( 'bulk_worker_is_running' )->willReturn( $this->site['bulk_worker_is_running'] ?? false );
		$site->method( 'event_worker_is_running' )->willReturn( $this->site['event_worker_is_running'] ?? false );
		$site->method( 'coverage_update_is_running' )->willReturn( $this->site['coverage_update_is_running'] ?? false );
		$site->method( 'database_is_current' )->willReturn( ! ( $this->site['database_is_old'] ?? false ) );
		$site->method( 'identity' )->willReturn( [ 'url' => 'https://shop.example.test', 'environment' => 'local', 'plugin' => 'test', 'database' => '16' ] );
		$site->method( 'forget' )->willReturnCallback( function ( array $touched ): void { $this->forgotten[] = $touched; } );
		$this->store = new CleanStartStore();

		return new CleanStartService( $this->store, $this->backup, new LocationFiles( $this->folder . '/geography' ), $site, new Logger() );
	}

	private function break_at( string $where ): void {
		$engine = self::PREFIX . 'delivery_engine_';
		$signal = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'";
		$this->remember_connection();
		if ( 'commit' === $where ) {
			$this->wpdb->reject_next_commit = true;
			return;
		}
		if ( 'reconnect' === $where ) {
			// WordPress opens a new connection by itself when one drops; deletes must not run on it.
			$pdo             = $this->wpdb->pdo();
			$GLOBALS['wpdb'] = new class( $pdo, self::PREFIX, $this->wpdb ) {
				public string $prefix;
				public string $options;
				public string $posts;
				public string $postmeta;
				public string $last_error = '';
				private bool $dropped = false;
				public function __construct( private \PDO $first, string $prefix, private RealMysqliWpdb $inner ) {
					$this->prefix   = $prefix;
					$this->options  = $prefix . 'options';
					$this->posts    = $prefix . 'posts';
					$this->postmeta = $prefix . 'postmeta';
				}
				public function __call( string $name, array $arguments ): mixed {
					if ( 'query' === $name && ! $this->dropped && str_contains( (string) $arguments[0], 'DELETE FROM `' . $this->prefix . 'delivery_engine_shipments`' ) ) {
						$this->dropped = true;
						$this->inner->close();
					}
					$out              = $this->inner->$name( ...$arguments );
					$this->last_error = $this->inner->last_error;

					return $out;
				}
			};
			return;
		}
		$sql = match ( $where ) {
			'delete'   => "BEFORE DELETE ON `{$engine}audit_log` FOR EACH ROW {$signal}",
			'scope'    => "BEFORE INSERT ON `{$engine}configuration_scopes` FOR EACH ROW {$signal}",
			'receipt'  => 'BEFORE INSERT ON `' . self::PREFIX . "options` FOR EACH ROW IF NEW.option_name = '" . CleanStartPolicy::RECEIPTS_OPTION . "' THEN {$signal}; END IF",
			'location' => "AFTER DELETE ON `{$engine}delivery_offers` FOR EACH ROW UPDATE `{$engine}geography_locations` SET canonical_name = 'Changed'",
			'order'    => "AFTER DELETE ON `{$engine}delivery_offers` FOR EACH ROW UPDATE `" . self::PREFIX . 'wc_orders` SET date_updated_gmt = UTC_TIMESTAMP() WHERE id = 13',
			'late_row' => "AFTER DELETE ON `{$engine}delivery_offers` FOR EACH ROW INSERT INTO `{$engine}suppliers` (internal_code, internal_name) VALUES ('late', 'late')",
		};
		self::assertNotFalse( $this->wpdb->query( 'CREATE TRIGGER `' . self::PREFIX . 'break` ' . $sql ), $this->wpdb->last_error );
	}

	private function drop_triggers(): void {
		$this->wpdb->query( 'DROP TRIGGER IF EXISTS `' . self::PREFIX . 'break`' );
	}

	private function remember_connection(): void {
		$env = static fn ( string $name, string $default ): string => (string) ( getenv( 'CETECH_DE_REAL_DB_' . $name ) ?: $default );
		$this->wpdb->remember_reconnect(
			sprintf( 'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $env( 'HOST', '127.0.0.1' ), (int) $env( 'PORT', '33078' ), $env( 'NAME', 'cetech_geo11' ) ),
			$env( 'USER', 'root' ),
			$env( 'PASSWORD', 'geo11pass' )
		);
	}

	/** @return array<string, list<array<string, mixed>>> All rows of all tables, without the clean start's own receipts. */
	private function every_row(): array {
		$out = [];
		foreach ( $this->tables() as $table ) {
			$out[ $table ] = $this->wpdb->get_results( "SELECT * FROM `{$table}`" . ( self::PREFIX . 'options' === $table ? " WHERE option_name <> '" . CleanStartPolicy::RECEIPTS_OPTION . "'" : '' ) );
		}

		return $out;
	}

	/** @return array<string, list<array<string, mixed>>> */
	private function everything_that_stays(): array {
		$out = [];
		foreach ( CleanStartPolicy::KEPT_TABLES as $suffix ) {
			$out[ $suffix ] = $this->wpdb->get_results( 'SELECT * FROM `' . TableNames::for( $suffix ) . '`' );
			self::assertNotSame( [], $out[ $suffix ], $suffix );
		}
		foreach ( [ 'posts' => '1 = 1', 'wc_orders' => '1 = 1', 'other_plugin' => '1 = 1', 'options' => "option_value LIKE 'keep%'", 'postmeta' => "meta_value LIKE 'keep%'", 'wc_orders_meta' => "meta_value LIKE 'keep%'", 'woocommerce_order_itemmeta' => "meta_value LIKE 'keep%'", 'usermeta' => "meta_value LIKE '%keep%'", 'woocommerce_sessions' => "session_value LIKE '%keep%'" ] as $table => $where ) {
			$out[ $table ] = $this->wpdb->get_results( 'SELECT * FROM `' . self::PREFIX . "{$table}` WHERE {$where}" );
			self::assertNotSame( [], $out[ $table ], $table );
		}

		return $out;
	}

	private function create_tables(): void {
		$prefix = self::PREFIX . 'delivery_engine_';
		$all    = [];
		foreach ( [ Tables\ScopedConfigurationSchema::class, Tables\ShipmentSchema::class, Tables\BulkJobSchema::class, Tables\GeographySchema::class, Tables\CoverageSchema::class, Tables\OperationStoreSchema::class, Tables\RuleLifecycleSchema::class, Tables\DeliveryQuoteSchema::class, Tables\PromiseStorageSchema::class, Tables\ShipmentPromiseSchema::class, Tables\FixedPromotionBudgetSchema::class, Tables\EventOutboxSchema::class, Tables\PickupScheduleSchema::class, Tables\RiderSchema::class, Tables\ReturnSchema::class ] as $schema ) {
			$all = [ ...$all, ...array_values( $schema::create_table_statements( self::CHARSET, $prefix ) ) ];
		}
		// The first two migrations hold their SQL themselves and need WordPress to run.
		foreach ( [ '20260705160000_create_configuration_tables', '20260705170000_create_product_delivery_rules_table' ] as $file ) {
			$source = (string) file_get_contents( dirname( __DIR__, 3 ) . "/database/migrations/{$file}.php" );
			preg_match_all( "/TableNames::for\( '([a-z_]+)' \);\s+\\\$sql = \"CREATE TABLE \{\\\$table\} (\(.*?\)) \{\\\$charset_collate\};\"/s", $source, $found, PREG_SET_ORDER );
			self::assertNotSame( [], $found );
			foreach ( $found as [ , $suffix, $columns ] ) {
				$all[] = "CREATE TABLE {$prefix}{$suffix} {$columns} " . self::CHARSET;
			}
		}
		$p   = self::PREFIX;
		$all = [
			...$all,
			"CREATE TABLE {$p}options (option_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, option_name varchar(191) NOT NULL UNIQUE, option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes')",
			"CREATE TABLE {$p}posts (ID bigint unsigned NOT NULL PRIMARY KEY, post_type varchar(20) NOT NULL, post_status varchar(20) NOT NULL)",
			"CREATE TABLE {$p}postmeta (meta_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, post_id bigint unsigned NOT NULL, meta_key varchar(255), meta_value longtext)",
			"CREATE TABLE {$p}usermeta (umeta_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id bigint unsigned NOT NULL, meta_key varchar(255), meta_value longtext)",
			"CREATE TABLE {$p}wc_orders (id bigint unsigned NOT NULL PRIMARY KEY, type varchar(20), status varchar(20), total_amount decimal(26,8), date_updated_gmt datetime NULL)",
			"CREATE TABLE {$p}wc_orders_meta (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, order_id bigint unsigned, meta_key varchar(255), meta_value longblob)",
			"CREATE TABLE {$p}woocommerce_order_itemmeta (meta_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, order_item_id bigint unsigned NOT NULL, meta_key varchar(255), meta_value longtext)",
			"CREATE TABLE {$p}woocommerce_sessions (session_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, session_key char(32) NOT NULL UNIQUE, session_value longtext NOT NULL, session_expiry bigint unsigned NOT NULL)",
			"CREATE TABLE {$p}other_plugin (id int NOT NULL PRIMARY KEY, note varchar(50))",
		];
		foreach ( $all as $sql ) {
			self::assertNotFalse( $this->wpdb->query( $sql ), $this->wpdb->last_error . "\n" . $sql );
		}
	}

	private function fill(): void {
		foreach ( [ ...CleanStartPolicy::CLEARED_TABLES, ...CleanStartPolicy::KEPT_TABLES ] as $suffix ) {
			$this->fill_table( TableNames::for( $suffix ) );
		}
		$engine = self::PREFIX . 'delivery_engine_';
		$this->wpdb->query( "UPDATE `{$engine}geography_packs` SET country_code = 'GH', status = 'ready'" );
		$this->wpdb->query( "UPDATE `{$engine}bulk_jobs` SET status = 'completed'" );
		$this->wpdb->query( "UPDATE `{$engine}shipments` SET order_id = 11" );

		$add = fn ( string $table, array ...$rows ) => array_map( fn ( array $row ) => self::assertNotFalse( $this->wpdb->insert( self::PREFIX . $table, $row ), $this->wpdb->last_error ), $rows );
		foreach ( [ ...CleanStartPolicy::CLEARED_OPTIONS, 'cetech_de_api_req_example', '_transient_cetech_de_admin_draft_1' ] as $name ) {
			$add( 'options', [ 'option_name' => $name, 'option_value' => 'goes' ] );
		}
		foreach ( [ ...array_diff( CleanStartPolicy::KEPT_OPTIONS, [ CleanStartPolicy::RECEIPTS_OPTION ] ), 'cetech_de_enable_shipment_records', 'cetechXdeXapiXreqXother', 'siteurl' ] as $name ) {
			$add( 'options', [ 'option_name' => $name, 'option_value' => 'keep ' . $name ] );
		}
		$add( 'options', [ 'option_name' => 'woocommerce_custom_orders_table_enabled', 'option_value' => 'yes' ] );
		$add( 'wc_orders', [ 'id' => 11, 'type' => 'shop_order', 'status' => 'wc-processing', 'total_amount' => '130' ], [ 'id' => 12, 'type' => 'shop_order', 'status' => 'wc-completed', 'total_amount' => '50' ], [ 'id' => 13, 'type' => 'shop_order', 'status' => 'wc-processing', 'total_amount' => '5' ], [ 'id' => 31, 'type' => 'shop_order', 'status' => 'wc-pending', 'total_amount' => '9' ] );
		$add( 'wc_orders_meta', [ 'order_id' => 11, 'meta_key' => '_cetech_de_delivery_snapshot', 'meta_value' => "\xff\xfe raw" ], [ 'order_id' => 12, 'meta_key' => '_cetech_de_pickup_collection', 'meta_value' => 'goes' ], [ 'order_id' => 13, 'meta_key' => '_other_plugin', 'meta_value' => 'keep' ], [ 'order_id' => 11, 'meta_key' => '_billing_note', 'meta_value' => 'keep' ] );
		$add( 'posts', [ 'ID' => 31, 'post_type' => 'shop_order', 'post_status' => 'wc-pending' ], [ 'ID' => 32, 'post_type' => 'product', 'post_status' => 'publish' ] );
		$add( 'postmeta', [ 'post_id' => 31, 'meta_key' => '_cetech_de_delivery_snapshot', 'meta_value' => 'goes' ], [ 'post_id' => 32, 'meta_key' => '_price', 'meta_value' => 'keep' ] );
		$add( 'woocommerce_order_itemmeta', [ 'order_item_id' => 41, 'meta_key' => 'cetech_de_group_id', 'meta_value' => 'goes' ], [ 'order_item_id' => 41, 'meta_key' => '_qty', 'meta_value' => 'keep' ] );
		$add( 'usermeta', [ 'user_id' => 7, 'meta_key' => 'cetech_de_dismissed_notices', 'meta_value' => 'goes' ], [ 'user_id' => 7, 'meta_key' => '_woocommerce_persistent_cart_1', 'meta_value' => serialize( [ 'cetech_de_delivery_selection' => 1 ] ) ], [ 'user_id' => 8, 'meta_key' => '_woocommerce_persistent_cart_1', 'meta_value' => serialize( [ 'keep' => 1 ] ) ], [ 'user_id' => 7, 'meta_key' => 'nickname', 'meta_value' => 'keep' ] );
		$add( 'woocommerce_sessions', [ 'session_key' => 'a', 'session_value' => serialize( [ 'cart' => serialize( [ 'cetech_de_delivery_selection' => 1 ] ) ] ), 'session_expiry' => 1 ], [ 'session_key' => 'b', 'session_value' => serialize( [ 'cart' => 'keep' ] ), 'session_expiry' => 1 ] );
		$add( 'other_plugin', [ 'id' => 1, 'note' => 'cetech_de_delivery_selection' ] );
	}

	/** One row with a value in every column that needs one. */
	private function fill_table( string $table ): void {
		$row = [];
		foreach ( $this->wpdb->get_results( "SHOW COLUMNS FROM `{$table}`" ) as $column ) {
			if ( 'NO' !== $column['Null'] || null !== $column['Default'] || str_contains( $column['Extra'], 'auto_increment' ) || str_contains( strtoupper( $column['Extra'] ), 'GENERATED' ) ) {
				continue;
			}
			$row[ $column['Field'] ] = match ( true ) {
				1 === preg_match( '/int|decimal|float|double/', $column['Type'] ) => 1,
				str_contains( $column['Type'], 'date' ) => '2026-12-24 00:00:00',
				default => 'x',
			};
		}
		self::assertNotFalse( $this->wpdb->insert( $table, $row ), $table . ': ' . $this->wpdb->last_error );
	}

	private function drop_tables(): void {
		foreach ( $this->tables() as $table ) {
			$this->wpdb->query( "DROP TABLE `{$table}`" );
		}
	}

	/** @return list<string> */
	private function tables(): array {
		return array_column( $this->wpdb->get_results( "SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'cleanst\\_%' ORDER BY 1" ), 't' );
	}

	private function rows_in( string $table ): int {
		return (int) $this->wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
	}

	private function option( string $name ): ?string {
		$value = $this->wpdb->get_var( 'SELECT option_value FROM `' . self::PREFIX . "options` WHERE option_name = '{$name}'" );

		return null === $value || false === $value ? null : (string) $value;
	}

	/** @param list<int> $ids @return list<int> */
	private function sorted( array $ids ): array {
		sort( $ids );

		return $ids;
	}
}
