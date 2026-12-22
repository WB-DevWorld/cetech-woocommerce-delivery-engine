<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\Operation;

use CetechDeliveryEngine\Domain\Operation\OperationCommitResult;
use CetechDeliveryEngine\Infrastructure\WordPress\OperationConnectionFactory;
use CetechDeliveryEngine\Infrastructure\WordPress\OperationConnectionMysqliTransport;
use CetechDeliveryEngine\Tests\Support\Operation\AdapterProofWpdb;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The native factory with a db.php drop-in, against a real server. Runs on MariaDB and MySQL.
 * Each test owns its process because the factory reads WordPress constants and `\wpdb`.
 */
#[Group( 'operation-store-real-db' )]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OperationConnectionAdapterRealDatabaseTest extends TestCase {

	private \mysqli $database;
	private string $prefix;
	private string $content;
	private string $other = '';

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/Operation/AdapterProofWpdb.php';
		define( 'DB_HOST', self::setting( 'HOST', '127.0.0.1' ) . ':' . self::setting( 'PORT', '3306' ) );
		define( 'DB_USER', self::setting( 'USER', 'root' ) );
		define( 'DB_PASSWORD', self::setting( 'PASSWORD', '' ) );
		define( 'DB_NAME', self::setting( 'NAME', '' ) );
		$this->content = sys_get_temp_dir() . '/cetech-de-adapter-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->content );
		define( 'WP_CONTENT_DIR', $this->content );
		$this->prefix = 'adp' . bin2hex( random_bytes( 4 ) ) . '_';
		$this->database = $this->connect();
		$this->create_options( DB_NAME );
	}

	protected function tearDown(): void {
		$this->database->query( "DROP TABLE IF EXISTS `{$this->prefix}options`" );
		if ( '' !== $this->other ) {
			$this->database->query( "DROP DATABASE IF EXISTS `{$this->other}`" );
		}
		$this->database->close();
		if ( is_file( $this->content . '/db.php' ) ) {
			unlink( $this->content . '/db.php' );
		}
		rmdir( $this->content );
	}

	public function test_without_a_drop_in_the_native_route_opens_without_asking_wpdb(): void {
		$wpdb = $GLOBALS['wpdb'] = new \wpdb( $this->connect(), $this->prefix );
		$session = ( new OperationConnectionFactory() )->open();
		self::assertSame( [], $wpdb->queries );
		self::assertTrue( $session->retire() );
	}

	public function test_a_drop_in_on_the_same_database_opens_and_commits(): void {
		$this->install_drop_in();
		$wpdb = $GLOBALS['wpdb'] = new AdapterProofWpdb( $this->connect(), $this->prefix );
		$session = ( new OperationConnectionFactory() )->open();
		self::assertCount( 1, $wpdb->queries );
		self::assertFalse( $wpdb->suppress_errors, 'The adapter error setting is restored.' );
		self::assertTrue( $session->begin() );
		self::assertTrue( $session->validate_tables( [ $this->prefix . 'options' ] ) );
		self::assertSame( 1, $session->query( $session->prepare( "INSERT INTO `{$this->prefix}options` (option_name, option_value, autoload) VALUES (%s, %s, %s)", 'guarded', 'written', 'off' ) ) );
		self::assertSame( OperationCommitResult::Acknowledged, $session->commit() );
		self::assertSame( 'written', $this->database->query( "SELECT option_value FROM `{$this->prefix}options` WHERE option_name='guarded'" )->fetch_row()[0] );
		self::assertSame( 1, preg_match( "/IS_USED_LOCK\('([^']+)'\)/", $wpdb->queries[0], $lock ) );
		self::assertNull( $this->database->query( "SELECT IS_USED_LOCK('{$lock[1]}')" )->fetch_row()[0], 'The route proof leaves no advisory lock behind.' );
		self::assertTrue( $session->retire() );
	}

	public function test_a_drop_in_file_with_the_standard_class_is_also_proved(): void {
		$this->install_drop_in();
		$wpdb = $GLOBALS['wpdb'] = new \wpdb( $this->connect(), $this->prefix );
		$session = ( new OperationConnectionFactory() )->open();
		self::assertCount( 1, $wpdb->queries );
		self::assertTrue( $session->retire() );
	}

	public function test_a_drop_in_routed_to_another_database_refuses(): void {
		$this->install_drop_in();
		$this->other = DB_NAME . '_' . rtrim( $this->prefix, '_' );
		$this->database->query( "CREATE DATABASE `{$this->other}`" );
		$this->create_options( $this->other );
		$routed = $this->connect();
		$routed->select_db( $this->other );
		$GLOBALS['wpdb'] = new AdapterProofWpdb( $routed, $this->prefix );
		$this->assert_refused();
	}

	public function test_a_drop_in_that_cannot_see_the_lock_refuses(): void {
		$this->install_drop_in();
		$wpdb = $GLOBALS['wpdb'] = new AdapterProofWpdb( $this->connect(), $this->prefix );
		// Another server or a replica answers that nobody holds the lock.
		$wpdb->rewrite = static fn ( string $sql ): string => (string) preg_replace( "/IS_USED_LOCK\('[^']+'\)/", 'NULL', $sql );
		$this->assert_refused();
		self::assertCount( 1, $wpdb->queries );
	}

	public function test_transaction_state_is_exact_on_this_server(): void {
		$transport = OperationConnectionMysqliTransport::connect( self::setting( 'HOST', '127.0.0.1' ), DB_USER, DB_PASSWORD, DB_NAME, (int) self::setting( 'PORT', '3306' ) );
		self::assertFalse( $transport->transaction_state()['in_transaction'] );
		self::assertTrue( $transport->execute( 'START TRANSACTION' )->acknowledged );
		self::assertTrue( $transport->transaction_state()['in_transaction'], 'An empty transaction is already open.' );
		self::assertTrue( $transport->execute( "INSERT INTO `{$this->prefix}options` (option_name, option_value, autoload) VALUES ('probe','1','off')" )->acknowledged );
		self::assertTrue( $transport->transaction_state()['in_transaction'] );
		self::assertTrue( $transport->execute( 'ROLLBACK' )->acknowledged );
		self::assertFalse( $transport->transaction_state()['in_transaction'] );
		self::assertSame( '0', (string) $this->database->query( "SELECT COUNT(*) FROM `{$this->prefix}options` WHERE option_name='probe'" )->fetch_row()[0], 'The probe never commits the unit.' );
		// An implicit commit ends the unit; the state must say so.
		$transport->execute( 'START TRANSACTION' );
		$transport->execute( "ALTER TABLE `{$this->prefix}options` COMMENT='probe'" );
		self::assertFalse( $transport->transaction_state()['in_transaction'] );
		self::assertTrue( $transport->close() );
	}

	public function test_a_locking_read_returns_a_row_committed_after_the_snapshot(): void {
		$transport = OperationConnectionMysqliTransport::connect( self::setting( 'HOST', '127.0.0.1' ), DB_USER, DB_PASSWORD, DB_NAME, (int) self::setting( 'PORT', '3306' ) );
		$table = "`{$this->prefix}options`";
		self::assertTrue( $transport->execute( 'START TRANSACTION' )->acknowledged );
		self::assertSame( 'http://example.test', $transport->execute( "SELECT option_value FROM {$table} WHERE option_name='siteurl'" )->rows[0]['option_value'] );
		$this->database->query( "UPDATE {$table} SET option_value='newer' WHERE option_name='siteurl'" );
		$locked = $transport->execute( "SELECT option_value FROM {$table} WHERE option_name='siteurl' FOR UPDATE" );
		self::assertTrue( $locked->acknowledged, 'Error ' . $locked->errno );
		self::assertSame( 'newer', $locked->rows[0]['option_value'] );
		self::assertTrue( $transport->close() );
	}

	private function assert_refused(): void {
		try {
			( new OperationConnectionFactory() )->open();
			self::fail( 'An unproved database route was accepted.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Operation connection is unavailable.', $error->getMessage() );
		}
	}

	private function install_drop_in(): void {
		file_put_contents( $this->content . '/db.php', "<?php\n" );
	}

	private function create_options( string $database ): void {
		$this->database->query( "CREATE TABLE `{$database}`.`{$this->prefix}options` (option_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL, UNIQUE KEY option_name (option_name)) ENGINE=InnoDB" );
		$this->database->query( "INSERT INTO `{$database}`.`{$this->prefix}options` (option_name, option_value, autoload) VALUES ('siteurl','http://example.test','on')" );
	}

	private function connect(): \mysqli {
		return new \mysqli( self::setting( 'HOST', '127.0.0.1' ), DB_USER, DB_PASSWORD, DB_NAME, (int) self::setting( 'PORT', '3306' ) );
	}

	private static function setting( string $name, string $default ): string {
		return (string) ( getenv( 'CETECH_DE_REAL_DB_' . $name ) ?: $default );
	}
}
