<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStorageException;
use CetechDeliveryEngine\Infrastructure\EmergencyPause\WpdbEmergencyPauseStore;
use CetechDeliveryEngine\Infrastructure\Persistence\EmergencyControlStore;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\RecordingOptionsWpdb;
use PHPUnit\Framework\TestCase;

/** The portable store: `$wpdb` only, no MariaDB-only SQL, compare-and-swap by affected rows. */
final class WpdbEmergencyPauseStoreTest extends TestCase {

	private RecordingOptionsWpdb $db;
	/** @var list<array{0: string, 1: string}> */
	private array $deleted = [];

	protected function setUp(): void {
		$this->db      = new RecordingOptionsWpdb();
		$this->deleted = [];
	}

	private function store(): WpdbEmergencyPauseStore {
		return new WpdbEmergencyPauseStore( $this->db, function ( string $key, string $group ): bool {
			$this->deleted[] = [ $key, $group ];

			return true;
		} );
	}

	public function test_it_keeps_the_existing_option(): void {
		self::assertSame( 'cetech_de_checkout_control_v1', WpdbEmergencyPauseStore::OPTION_NAME );
		self::assertSame( EmergencyControlStore::OPTION_NAME, WpdbEmergencyPauseStore::OPTION_NAME );
	}

	public function test_absent_then_insert_then_read_after_write(): void {
		$store = $this->store();
		self::assertNull( $store->read() );
		self::assertTrue( $store->insert( '{"a":1}' ) );
		$row = $store->read();
		self::assertNotNull( $row );
		self::assertSame( '{"a":1}', $row->value );
		self::assertSame( 101, $row->option_id );
		self::assertFalse( $store->insert( '{"a":2}' ), 'A second first write loses on the unique option name.' );
		self::assertSame( '{"a":1}', $store->read()?->value );
	}

	public function test_compare_and_swap_succeeds_only_on_the_exact_expected_value(): void {
		$store = $this->store();
		$store->insert( 'revision-2' );
		self::assertFalse( $store->compare_and_swap( 'revision-1', 'revision-3' ), 'A stale expectation changes nothing.' );
		self::assertSame( 'revision-2', $store->read()?->value );
		self::assertTrue( $store->compare_and_swap( 'revision-2', 'revision-3' ) );
		self::assertFalse( $store->compare_and_swap( 'revision-2', 'revision-4' ), 'The second writer with the same expectation loses.' );
		self::assertFalse( $store->compare_and_swap( 'revision-3', 'revision-3' ), 'An unchanged value is never a successful write.' );
		self::assertSame( 'revision-3', $store->read()?->value );
	}

	public function test_the_sql_is_portable(): void {
		$store = $this->store();
		$store->read();
		$store->insert( 'x' );
		$store->compare_and_swap( 'x', 'y' );
		self::assertSame(
			[
				'SELECT option_id, option_value FROM `wp_options` WHERE option_name = %s LIMIT 1',
				'INSERT IGNORE INTO `wp_options` (option_name, option_value, autoload) VALUES (%s, %s, %s)',
				'UPDATE `wp_options` SET option_value = %s WHERE option_name = %s AND option_value = %s',
			],
			$this->db->templates
		);
	}

	public function test_no_mariadb_only_sql_or_private_connection_in_the_pause_path(): void {
		$root  = dirname( __DIR__, 3 ) . '/src/';
		$files = [
			'Infrastructure/EmergencyPause/WpdbEmergencyPauseStore.php',
			'Application/EmergencyPause/EmergencyPauseService.php',
			'Application/EmergencyPause/EmergencyPauseAuditTrail.php',
			'Presentation/Admin/EmergencyPause/EmergencyPauseControlScreen.php',
			'Presentation/Admin/EmergencyPause/EmergencyPauseBanner.php',
		];
		foreach ( $files as $file ) {
			// Code only: the comments explain why the option API is bypassed.
			$source = '';
			foreach ( token_get_all( (string) file_get_contents( $root . $file ) ) as $token ) {
				if ( ! is_array( $token ) || ! in_array( $token[0], [ T_COMMENT, T_DOC_COMMENT ], true ) ) {
					$source .= is_array( $token ) ? $token[1] : $token;
				}
			}
			foreach ( [ '@@', 'FORCE INDEX', 'FOR UPDATE', 'tx_isolation', 'in_transaction', 'mysqli', 'OperationConnection', 'OperationSession', 'OperationCoordinator', 'UTC_TIMESTAMP', 'update_option', 'get_option' ] as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $source, $file . ' must not use ' . $forbidden );
			}
		}
	}

	public function test_database_errors_are_storage_failures_not_an_absent_option(): void {
		$store                 = $this->store();
		$this->db->fail_next   = 'read';
		try {
			$store->read();
			self::fail( 'A failed read must not look like an absent option.' );
		} catch ( EmergencyPauseStorageException ) {
			self::addToAssertionCount( 1 );
		}
		$this->db->fail_next = 'write';
		$this->expectException( EmergencyPauseStorageException::class );
		$store->insert( 'x' );
	}

	public function test_an_unsafe_table_name_or_missing_database_is_refused(): void {
		$this->db->options = 'wp_options`; DROP TABLE x; --';
		try {
			$this->store()->read();
			self::fail( 'The table name must be refused.' );
		} catch ( EmergencyPauseStorageException ) {
			self::addToAssertionCount( 1 );
		}
		$old = $GLOBALS['wpdb'] ?? null;
		unset( $GLOBALS['wpdb'] );
		try {
			$this->expectException( EmergencyPauseStorageException::class );
			( new WpdbEmergencyPauseStore() )->read();
		} finally {
			if ( null !== $old ) {
				$GLOBALS['wpdb'] = $old;
			}
		}
	}

	public function test_invalidation_deletes_the_option_cache_keys(): void {
		$this->store()->invalidate();
		self::assertSame( [ [ 'cetech_de_checkout_control_v1', 'options' ], [ 'alloptions', 'options' ], [ 'notoptions', 'options' ] ], $this->deleted );
	}

	public function test_reads_ignore_a_stale_object_cache(): void {
		$GLOBALS['cetech_de_test_options']['cetech_de_checkout_control_v1'] = 'stale cached value';
		try {
			$this->db->rows['cetech_de_checkout_control_v1'] = [ 'id' => 5, 'value' => 'database value' ];
			self::assertSame( 'database value', $this->store()->read()?->value );
		} finally {
			unset( $GLOBALS['cetech_de_test_options']['cetech_de_checkout_control_v1'] );
		}
	}
}
