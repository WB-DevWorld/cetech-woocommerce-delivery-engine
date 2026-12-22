<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Core;

use CetechDeliveryEngine\Core\Versioning\MigrationInterface;
use CetechDeliveryEngine\Core\Versioning\MigrationLock;
use CetechDeliveryEngine\Core\Versioning\MigrationRunner;
use CetechDeliveryEngine\Core\Versioning\MigrationStatus;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Support\Logger;
use PHPUnit\Framework\TestCase;

/** Two requests during an upgrade must not both run the same DDL. */
final class MigrationRunnerLockTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) || ! function_exists( 'delete_option' ) ) {
			self::markTestSkipped( 'Needs the WordPress option stubs.' );
		}
		delete_option( SchemaVersion::OPTION_NAME );
		delete_option( MigrationStatus::OPTION_NAME );
	}

	protected function tearDown(): void {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( SchemaVersion::OPTION_NAME );
			delete_option( MigrationStatus::OPTION_NAME );
		}
		parent::tearDown();
	}

	private function lock( bool $grant ): MigrationLock {
		return new class( $grant ) implements MigrationLock {
			public int $acquired = 0;
			public int $released = 0;

			public function __construct( private bool $grant ) {}

			public function acquire(): bool {
				++$this->acquired;

				return $this->grant;
			}

			public function release(): void {
				++$this->released;
			}
		};
	}

	private function migration( string $version ): MigrationInterface {
		return new class( $version ) implements MigrationInterface {
			public int $runs = 0;

			public function __construct( private string $version ) {}

			public function get_id(): string {
				return 'lock_test_v' . $this->version;
			}

			public function get_version(): string {
				return $this->version;
			}

			public function up(): void {
				++$this->runs;
			}
		};
	}

	public function test_a_request_without_the_lock_skips_the_upgrade(): void {
		$lock      = $this->lock( false );
		$migration = $this->migration( '1' );
		$runner    = new MigrationRunner( new Logger(), $lock );
		$runner->set_migrations( [ $migration ] );
		$runner->run();

		self::assertSame( 0, $migration->runs );
		self::assertSame( SchemaVersion::FOUNDATION, SchemaVersion::get() );
		self::assertSame( 1, $lock->acquired );
		self::assertSame( 0, $lock->released );
	}

	public function test_the_holder_upgrades_and_releases(): void {
		$lock      = $this->lock( true );
		$migration = $this->migration( '1' );
		$runner    = new MigrationRunner( new Logger(), $lock );
		$runner->set_migrations( [ $migration ] );
		$runner->run();

		self::assertSame( 1, $migration->runs );
		self::assertSame( '1', SchemaVersion::get() );
		self::assertSame( 1, $lock->released );
	}

	public function test_an_up_to_date_request_never_takes_the_lock(): void {
		$first = new MigrationRunner( new Logger(), $this->lock( true ) );
		$first->set_migrations( [ $this->migration( '1' ) ] );
		$first->run();

		$lock   = $this->lock( true );
		$runner = new MigrationRunner( new Logger(), $lock );
		$runner->set_migrations( [ $this->migration( '1' ) ] );
		$runner->run();

		self::assertSame( 0, $lock->acquired );
	}
}
