<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\DataLifecycle;

use CetechDeliveryEngine\Bootstrap\DataLifecycleManifest;
use CetechDeliveryEngine\Bootstrap\FullDelete;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What uninstall.php does to a real database, with and without a confirmed full delete.
 *
 * @group full-delete-real-db
 */
final class FullDeleteRealDatabaseTest extends TestCase {

	private const PREFIX = 'fulldel_';

	private RealMysqliWpdb $wpdb;

	protected function setUp(): void {
		parent::setUp();
		$connection = RealMysqliWpdb::try_connect();
		if ( null === $connection ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->wpdb      = new RealMysqliWpdb( $connection->pdo(), self::PREFIX );
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->drop_tables();
		$this->fill();
		$role = new class() {
			/** @var array<string, bool> */
			public array $capabilities = [ 'manage_shipments' => true, 'edit_posts' => true ];
			public function has_cap( string $cap ): bool {
				return isset( $this->capabilities[ $cap ] );
			}
			public function remove_cap( string $cap ): void {
				unset( $this->capabilities[ $cap ] );
			}
		};
		$GLOBALS['cetech_de_test_roles']    = [ 'shop_manager' => $role ];
		$GLOBALS['cetech_de_test_wp_roles'] = (object) [ 'roles' => [ 'shop_manager' => [] ] ];
		$GLOBALS['cetech_de_test_options']  = [];
	}

	protected function tearDown(): void {
		if ( isset( $this->wpdb ) ) {
			$this->drop_tables();
		}
		unset( $GLOBALS['wpdb'], $GLOBALS['cetech_de_test_roles'], $GLOBALS['cetech_de_test_wp_roles'] );
		$GLOBALS['cetech_de_test_options'] = [];
		parent::tearDown();
	}

	/** @return array<string, array{mixed}> */
	public static function requests_that_do_not_count(): array {
		$now = time();

		return [
			'none'               => [ null ],
			'run out'            => [ [ 'format' => 1, 'requested_at' => $now - FullDelete::VALID_SECONDS, 'user_id' => 7 ] ],
			'from the future'    => [ [ 'format' => 1, 'requested_at' => $now + 3600, 'user_id' => 7 ] ],
			'without a person'   => [ [ 'format' => 1, 'requested_at' => $now, 'user_id' => 0 ] ],
			'of another format'  => [ [ 'format' => 2, 'requested_at' => $now, 'user_id' => 7 ] ],
			'a plain yes'        => [ '1' ],
		];
	}

	#[DataProvider( 'requests_that_do_not_count' )]
	public function test_without_a_valid_request_not_one_byte_changes( mixed $request ): void {
		if ( null !== $request ) {
			$GLOBALS['cetech_de_test_options'][ FullDelete::OPTION ] = $request;
		}
		$before = $this->database();
		$this->uninstall();
		self::assertSame( $before, $this->database() );
		self::assertTrue( $GLOBALS['cetech_de_test_roles']['shop_manager']->has_cap( 'manage_shipments' ) );
	}

	public function test_a_confirmed_request_deletes_all_of_ours_and_nothing_else(): void {
		self::assertTrue( FullDelete::request( 7 ) );
		$before = $this->database();
		$this->uninstall();
		$after = $this->database();

		$ours = array_map( static fn ( string $suffix ): string => self::PREFIX . 'delivery_engine_' . $suffix, DataLifecycleManifest::DOMAIN_TABLE_SUFFIXES );
		self::assertCount( 50, array_intersect( $ours, array_keys( $before ) ) );
		self::assertSame( [], array_values( array_intersect( $ours, array_keys( $after ) ) ) );
		foreach ( [ 'posts', 'postmeta', 'wc_orders', 'wc_orders_meta', 'woocommerce_order_itemmeta', 'delivery_engine_of_another_plugin' ] as $table ) {
			self::assertNotSame( [], $after[ self::PREFIX . $table ] );
			self::assertSame( $before[ self::PREFIX . $table ], $after[ self::PREFIX . $table ], $table );
		}
		self::assertSame( [ 'cetechXdeXother', 'my_cetech_de_option', 'siteurl', '_transient_other' ], array_column( $after[ self::PREFIX . 'options' ], 'option_name' ) );
		self::assertSame( [ 'nickname' ], array_column( $after[ self::PREFIX . 'usermeta' ], 'meta_key' ) );
		self::assertSame( [ 'edit_posts' => true ], $GLOBALS['cetech_de_test_roles']['shop_manager']->capabilities );
	}

	public function test_a_database_that_refuses_leaves_the_settings_as_they_were(): void {
		self::assertTrue( FullDelete::request( 7 ) );
		$before          = $this->database();
		$GLOBALS['wpdb'] = new class( $this->wpdb ) {
			public string $prefix;
			public string $options;
			public function __construct( private RealMysqliWpdb $inner ) {
				$this->prefix  = $inner->prefix;
				$this->options = $inner->options;
			}
			public function query( string $sql ): int|bool {
				return str_starts_with( $sql, 'DROP' ) ? false : $this->inner->query( $sql );
			}
			public function get_col( string $sql ): array {
				return $this->inner->get_col( $sql );
			}
		};
		$log = ini_set( 'error_log', '/dev/null' );
		try {
			self::assertFalse( FullDelete::run() );
		} finally {
			ini_set( 'error_log', (string) $log );
		}
		self::assertSame( $before, $this->database() );
		self::assertTrue( $GLOBALS['cetech_de_test_roles']['shop_manager']->has_cap( 'manage_shipments' ) );
	}

	private function uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'cetech-woocommerce-delivery-engine/cetech-woocommerce-delivery-engine.php' );
		}
		$log = ini_set( 'error_log', '/dev/null' ); // The upload folder does not exist in this test.
		( static function (): void {
			require dirname( __DIR__, 3 ) . '/uninstall.php';
		} )();
		ini_set( 'error_log', (string) $log );
	}

	private function fill(): void {
		$p   = self::PREFIX;
		$sql = [
			"CREATE TABLE {$p}options (option_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, option_name varchar(191) NOT NULL UNIQUE, option_value longtext NOT NULL)",
			"CREATE TABLE {$p}usermeta (umeta_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id bigint unsigned NOT NULL, meta_key varchar(255), meta_value longtext)",
		];
		foreach ( DataLifecycleManifest::DOMAIN_TABLE_SUFFIXES as $suffix ) {
			$sql[] = "CREATE TABLE {$p}delivery_engine_{$suffix} (id int NOT NULL)";
			$sql[] = "INSERT INTO {$p}delivery_engine_{$suffix} VALUES (1)";
		}
		foreach ( [ 'posts', 'postmeta', 'wc_orders', 'wc_orders_meta', 'woocommerce_order_itemmeta', 'delivery_engine_of_another_plugin' ] as $table ) {
			$sql[] = "CREATE TABLE {$p}{$table} (id int NOT NULL, meta_key varchar(100), meta_value longtext)";
			$sql[] = "INSERT INTO {$p}{$table} VALUES (11, '_cetech_de_delivery_snapshot', 'order detail')";
		}
		foreach ( [ ...DataLifecycleManifest::OPTIONS, 'cetech_de_api_req_example', 'cetech_de_from_an_older_version', '_transient_cetech_de_geo_x', '_transient_timeout_cetech_de_geo_x', 'cetechXdeXother', 'my_cetech_de_option', 'siteurl', '_transient_other' ] as $name ) {
			$sql[] = "INSERT INTO {$p}options (option_name, option_value) VALUES ('{$name}', 'x')";
		}
		foreach ( [ ...DataLifecycleManifest::USER_KEYS, 'nickname' ] as $key ) {
			$sql[] = "INSERT INTO {$p}usermeta (user_id, meta_key, meta_value) VALUES (7, '{$key}', 'x')";
		}
		foreach ( $sql as $statement ) {
			self::assertNotFalse( $this->wpdb->query( $statement ), $this->wpdb->last_error );
		}
	}

	/** @return array<string, list<array<string, mixed>>> */
	private function database(): array {
		$out = [];
		foreach ( $this->tables() as $table ) {
			$out[ $table ] = $this->wpdb->get_results( "SELECT * FROM `{$table}`" );
		}

		return $out;
	}

	private function drop_tables(): void {
		foreach ( $this->tables() as $table ) {
			$this->wpdb->query( "DROP TABLE `{$table}`" );
		}
	}

	/** @return list<string> */
	private function tables(): array {
		return array_column( $this->wpdb->get_results( "SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'fulldel\\_%' ORDER BY 1" ), 't' );
	}
}
