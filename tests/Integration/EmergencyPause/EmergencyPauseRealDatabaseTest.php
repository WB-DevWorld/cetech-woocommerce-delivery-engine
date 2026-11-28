<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseAuditTrail;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseService;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStorageException;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStore;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStoredRow;
use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState;
use CetechDeliveryEngine\Infrastructure\EmergencyPause\WpdbEmergencyPauseStore;
use CetechDeliveryEngine\Infrastructure\Persistence\AbstractWpdbRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbAuditLogRepository;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The portable pause store on a real MariaDB/MySQL server, through two separate connections:
 * the compare-and-swap race, a writer blocked by an open transaction, the first-row race, the
 * read after the write, old rows, the audit rollback and a single automatic resume.
 *
 * Skips when no isolated database is reachable, because the default suite also loads this
 * folder; the real-database CI job pins this class's count so a skip there cannot pass silently.
 */
#[Group( 'emergency-pause-real-db' )]
final class EmergencyPauseRealDatabaseTest extends TestCase {

	private const PREFIX = 'l3pause_';
	private const OPTION = 'cetech_de_checkout_control_v1';
	private const NOW = 1800000000;
	private const ADMIN = 7;
	private const OTHER_ADMIN = 8;

	private RealMysqliWpdb $a;
	private RealMysqliWpdb $b;
	private int $now = self::NOW;
	private mixed $previous_wpdb = null;

	private static bool $unreachable = false;

	protected function setUp(): void {
		AbstractWpdbRepository::reset_transaction_state();
		$first  = self::$unreachable ? null : RealMysqliWpdb::try_connect();
		$second = null === $first ? null : RealMysqliWpdb::try_connect();
		if ( ! $first instanceof RealMysqliWpdb || ! $second instanceof RealMysqliWpdb ) {
			self::$unreachable = true;
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->a             = new RealMysqliWpdb( $first->pdo(), self::PREFIX );
		$this->b             = new RealMysqliWpdb( $second->pdo(), self::PREFIX );
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = $this->a;
		$this->install();
	}

	protected function tearDown(): void {
		AbstractWpdbRepository::reset_transaction_state();
		if ( isset( $this->a ) ) {
			$this->a->pdo()->exec( 'DROP TABLE IF EXISTS `' . self::PREFIX . 'options`' );
			$this->a->pdo()->exec( 'DROP TABLE IF EXISTS `' . self::PREFIX . 'delivery_engine_audit_log`' );
		}
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
	}

	public function test_read_after_write_is_seen_by_another_connection_and_never_from_the_object_cache(): void {
		$GLOBALS['cetech_de_test_options'][ self::OPTION ] = 'stale cached value';
		try {
			$saved = $this->on( $this->a, fn () => $this->service( $this->a )->pause( self::ADMIN, 1, 'Courier strike', null ) );
			self::assertSame( 'saved', $saved->status );
			$read = $this->on( $this->b, fn () => $this->service( $this->b )->read( 1 ) );
			self::assertTrue( $read->available );
			self::assertFalse( $read->state?->enabled() );
			self::assertSame( 2, $read->state?->revision );
		} finally {
			unset( $GLOBALS['cetech_de_test_options'][ self::OPTION ] );
		}
		$row = $this->row();
		self::assertSame( 'off', $row['autoload'] );
		self::assertStringStartsWith( '{"format_version":2,"site_id":1,"state":"checkout_suspended","revision":2,"reason":"Courier strike"', $row['option_value'] );
		self::assertLessThanOrEqual( EmergencyControlState::MAX_BYTES, strlen( $row['option_value'] ) );
		self::assertSame( [ 'emergency_pause.pause' ], $this->audit_actions() );
	}

	public function test_two_writers_on_the_same_revision_one_wins_and_the_other_gets_a_conflict(): void {
		$this->on( $this->a, fn () => $this->service( $this->a )->pause( self::ADMIN, 1, 'Courier strike', null ) );
		// B has read revision 2; A resumes on its own connection before B's swap runs.
		$racing = new class( new WpdbEmergencyPauseStore( $this->b, static fn (): bool => true ) ) implements EmergencyPauseStore {
			public ?\Closure $before_swap = null;
			public function __construct( private EmergencyPauseStore $inner ) {}
			public function read(): ?EmergencyPauseStoredRow { return $this->inner->read(); }
			public function insert( string $value ): bool { return $this->inner->insert( $value ); }
			public function compare_and_swap( string $expected, string $value ): bool {
				if ( null !== $this->before_swap ) { $run = $this->before_swap; $this->before_swap = null; $run(); }
				return $this->inner->compare_and_swap( $expected, $value );
			}
			public function invalidate(): void { $this->inner->invalidate(); }
		};
		$winner = null;
		$racing->before_swap = function () use ( &$winner ): void {
			$winner = $this->on( $this->a, fn () => $this->service( $this->a )->resume( self::OTHER_ADMIN, 2 ) );
		};
		$loser = $this->on( $this->b, fn () => $this->service( $this->b, $racing )->update( self::ADMIN, 2, 'Courier strike, longer', null ) );
		self::assertSame( 'saved', $winner?->status );
		self::assertSame( 'conflict', $loser->status );
		self::assertFalse( $loser->snapshot?->record->paused(), 'The conflict shows what was committed.' );
		self::assertStringContainsString( '"state":"enabled","revision":3', $this->row()['option_value'] );
		self::assertSame( [ 'emergency_pause.pause', 'emergency_pause.resume' ], $this->audit_actions(), 'The loser left no audit row.' );
	}

	public function test_a_writer_blocked_by_an_open_transaction_cannot_overwrite_the_change(): void {
		$this->on( $this->a, fn () => $this->service( $this->a )->pause( self::ADMIN, 1, 'Courier strike', null ) );
		$opened = $this->row()['option_value'];
		$store_a = new WpdbEmergencyPauseStore( $this->a, static fn (): bool => true );
		$store_b = new WpdbEmergencyPauseStore( $this->b, static fn (): bool => true );
		$this->b->pdo()->exec( 'SET SESSION innodb_lock_wait_timeout = 1' );

		$this->a->query( 'START TRANSACTION' );
		self::assertTrue( $store_a->compare_and_swap( $opened, str_replace( '"revision":2', '"revision":3', $opened ) ) );
		self::assertSame( $opened, $store_b->read()?->value, 'A plain read neither waits nor sees the uncommitted change.' );
		try {
			$store_b->compare_and_swap( $opened, str_replace( '"revision":2', '"revision":9', $opened ) );
			self::fail( 'The second writer must wait on the row and time out.' );
		} catch ( EmergencyPauseStorageException ) {
			self::addToAssertionCount( 1 );
		}
		$this->a->query( 'COMMIT' );

		self::assertFalse( $store_b->compare_and_swap( $opened, str_replace( '"revision":2', '"revision":9', $opened ) ), 'After the commit the stale expectation matches nothing.' );
		self::assertStringContainsString( '"revision":3', (string) $store_b->read()?->value );
	}

	public function test_the_first_write_on_an_absent_option_has_exactly_one_winner(): void {
		$store_a = new WpdbEmergencyPauseStore( $this->a, static fn (): bool => true );
		$store_b = new WpdbEmergencyPauseStore( $this->b, static fn (): bool => true );
		self::assertNull( $store_b->read() );
		self::assertTrue( $store_a->insert( '{"writer":"a"}' ) );
		self::assertFalse( $store_b->insert( '{"writer":"b"}' ) );
		self::assertSame( '{"writer":"a"}', $store_b->read()?->value );
		self::assertSame( 1, (int) $this->a->pdo()->query( 'SELECT COUNT(*) FROM `' . self::PREFIX . "options` WHERE option_name = '" . self::OPTION . "'" )->fetchColumn() );
	}

	public function test_an_old_format_one_row_reads_and_the_first_change_continues_its_revision(): void {
		$legacy = EmergencyControlState::record_json( 1, 'checkout_suspended', 4, 'incident_pause', 3, 1790000000 );
		$this->a->pdo()->exec( 'INSERT INTO `' . self::PREFIX . 'options` (option_name, option_value, autoload) VALUES (' . $this->a->pdo()->quote( self::OPTION ) . ', ' . $this->a->pdo()->quote( $legacy ) . ", 'yes')" );
		$read = $this->on( $this->b, fn () => $this->service( $this->b )->read( 1 ) );
		self::assertFalse( $read->state?->enabled() );
		self::assertSame( 4, $read->state?->revision );
		self::assertSame( 'saved', $this->on( $this->a, fn () => $this->service( $this->a )->resume( self::ADMIN, 4 ) )->status );
		$row = $this->row();
		self::assertStringContainsString( '"format_version":2,"site_id":1,"state":"enabled","revision":5', $row['option_value'] );
		self::assertSame( 'yes', $row['autoload'], 'An existing row keeps its autoload setting.' );
	}

	public function test_an_audit_failure_rolls_back_the_change_in_the_same_transaction(): void {
		$this->a->pdo()->exec( 'DROP TABLE `' . self::PREFIX . 'delivery_engine_audit_log`' );
		$outcome = $this->on( $this->a, fn () => $this->service( $this->a, null, true )->pause( self::ADMIN, 1, 'Courier strike', null ) );
		self::assertSame( 'unavailable', $outcome->status );
		self::assertNull( $this->row(), 'The insert was rolled back with the failed audit row.' );
		self::assertFalse( AbstractWpdbRepository::shared_transaction_is_open() );
	}

	public function test_the_production_unit_commits_the_change_and_its_audit_row_together(): void {
		$outcome = $this->on( $this->a, fn () => $this->service( $this->a, null, true )->pause( self::ADMIN, 1, 'Courier strike', null ) );
		self::assertSame( 'saved', $outcome->status );
		self::assertNotNull( $this->row() );
		self::assertSame( [ 'emergency_pause.pause' ], $this->audit_actions() );
		self::assertFalse( AbstractWpdbRepository::shared_transaction_is_open() );
	}

	public function test_two_observers_of_a_passed_end_time_record_one_automatic_resume(): void {
		$end = ( new \DateTimeImmutable( '@' . ( self::NOW + 600 ) ) )->format( 'Y-m-d\TH:i' );
		$this->on( $this->a, fn () => $this->service( $this->a )->pause( self::ADMIN, 1, 'Courier strike', $end ) );
		$this->now = self::NOW + 600;
		$racing = new class( new WpdbEmergencyPauseStore( $this->a, static fn (): bool => true ) ) implements EmergencyPauseStore {
			public ?\Closure $before_swap = null;
			public function __construct( private EmergencyPauseStore $inner ) {}
			public function read(): ?EmergencyPauseStoredRow { return $this->inner->read(); }
			public function insert( string $value ): bool { return $this->inner->insert( $value ); }
			public function compare_and_swap( string $expected, string $value ): bool {
				if ( null !== $this->before_swap ) { $run = $this->before_swap; $this->before_swap = null; $run(); }
				return $this->inner->compare_and_swap( $expected, $value );
			}
			public function invalidate(): void { $this->inner->invalidate(); }
		};
		$racing->before_swap = function (): void {
			self::assertTrue( $this->on( $this->b, fn () => $this->service( $this->b )->read( 1 ) )->state?->enabled() );
		};
		$read = $this->on( $this->a, fn () => $this->service( $this->a, $racing )->read( 1 ) );
		self::assertTrue( $read->state?->enabled() );
		self::assertSame( 3, $read->state?->revision );
		self::assertSame( [ 'emergency_pause.pause', 'emergency_pause.auto_resume' ], $this->audit_actions() );
	}

	private function service( RealMysqliWpdb $db, ?EmergencyPauseStore $store = null, bool $production_unit = false ): EmergencyPauseService {
		$unit = $production_unit
			? [ AbstractWpdbRepository::class, 'run_shared_unit' ]
			: static function ( callable $work ) use ( $db ): mixed {
				// One transaction on this connection, as run_shared_unit opens on the global connection.
				$db->query( 'START TRANSACTION' );
				try {
					$result = $work();
				} catch ( \Throwable $error ) {
					$db->query( 'ROLLBACK' );
					throw $error;
				}
				$db->query( 'COMMIT' );

				return $result;
			};

		return new EmergencyPauseService(
			$store ?? new WpdbEmergencyPauseStore( $db, static fn (): bool => true ),
			new EmergencyPauseAuditTrail( new WpdbAuditLogRepository(), static fn (): string => 'shop.example' ),
			static fn ( int $actor ): bool => in_array( $actor, [ self::ADMIN, self::OTHER_ADMIN ], true ),
			fn (): int => $this->now,
			$unit,
			true,
			static fn (): int => 1,
			static fn (): \DateTimeZone => new \DateTimeZone( 'UTC' )
		);
	}

	/** Run with `$db` as the global connection, as one PHP request would. */
	private function on( RealMysqliWpdb $db, \Closure $work ): mixed {
		$previous        = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $db;
		try {
			return $work();
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}
	}

	/** @return array<string, mixed>|null */
	private function row(): ?array {
		$row = $this->a->pdo()->query( 'SELECT option_value, autoload FROM `' . self::PREFIX . "options` WHERE option_name = '" . self::OPTION . "'" )->fetch( \PDO::FETCH_ASSOC );

		return is_array( $row ) ? $row : null;
	}

	/** @return list<string> */
	private function audit_actions(): array {
		$rows = $this->a->pdo()->query( 'SELECT action FROM `' . self::PREFIX . 'delivery_engine_audit_log` ORDER BY id' )->fetchAll( \PDO::FETCH_COLUMN, 0 );

		return array_map( 'strval', is_array( $rows ) ? $rows : [] );
	}

	private function install(): void {
		$pdo = $this->a->pdo();
		$pdo->exec( 'DROP TABLE IF EXISTS `' . self::PREFIX . 'options`' );
		$pdo->exec( 'DROP TABLE IF EXISTS `' . self::PREFIX . 'delivery_engine_audit_log`' );
		$pdo->exec( 'CREATE TABLE `' . self::PREFIX . "options` (option_id bigint unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL DEFAULT '', option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci" );
		$pdo->exec( 'CREATE TABLE `' . self::PREFIX . 'delivery_engine_audit_log` (id bigint unsigned NOT NULL AUTO_INCREMENT, actor_user_id bigint unsigned DEFAULT NULL, action varchar(64) NOT NULL, entity_type varchar(64) NOT NULL, entity_id bigint unsigned DEFAULT NULL, previous_value longtext DEFAULT NULL, new_value longtext DEFAULT NULL, site_context varchar(255) DEFAULT NULL, created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY entity_type (entity_type), KEY entity_id (entity_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' );
	}
}
