<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Persistence;

use CetechDeliveryEngine\Infrastructure\Persistence\AbstractWpdbRepository;
use PHPUnit\Framework\TestCase;

/**
 * Coverage, geography and shipment writes used to send their own START TRANSACTION. Inside an
 * already open transaction MySQL then commits the outer one silently. They now join it instead.
 */
final class SharedTransactionJoinTest extends TestCase {

	private object $wpdb;

	protected function setUp(): void {
		parent::setUp();
		AbstractWpdbRepository::reset_transaction_state();
		$this->wpdb = new class() {
			/** @var list<string> */
			public array $sql = [];
			public string $last_error = '';

			public function query( string $sql ): int|bool {
				$this->sql[] = $sql;

				return true;
			}
		};
		$GLOBALS['wpdb'] = $this->wpdb;
	}

	protected function tearDown(): void {
		AbstractWpdbRepository::reset_transaction_state();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_an_outermost_caller_owns_start_and_commit(): void {
		self::assertTrue( AbstractWpdbRepository::begin_shared_transaction() );
		self::assertTrue( AbstractWpdbRepository::shared_transaction_is_open() );
		self::assertTrue( AbstractWpdbRepository::commit_shared_transaction() );
		self::assertFalse( AbstractWpdbRepository::shared_transaction_is_open() );
		self::assertSame( [ 'START TRANSACTION', 'COMMIT' ], $this->wpdb->sql );
	}

	public function test_a_caller_inside_a_shared_unit_joins_it_without_a_second_start(): void {
		AbstractWpdbRepository::run_shared_unit(
			static function (): void {
				AbstractWpdbRepository::begin_shared_transaction();
				AbstractWpdbRepository::commit_shared_transaction();
				self::assertTrue( AbstractWpdbRepository::shared_transaction_is_open() );
			}
		);

		self::assertSame( [ 'START TRANSACTION', 'COMMIT' ], $this->wpdb->sql );
		self::assertFalse( AbstractWpdbRepository::shared_transaction_is_open() );
	}

	public function test_a_joined_rollback_leaves_the_rollback_to_the_owner(): void {
		AbstractWpdbRepository::begin_shared_transaction();
		AbstractWpdbRepository::begin_shared_transaction();
		self::assertTrue( AbstractWpdbRepository::rollback_shared_transaction() );
		self::assertTrue( AbstractWpdbRepository::shared_transaction_is_open() );
		self::assertTrue( AbstractWpdbRepository::rollback_shared_transaction() );

		self::assertSame( [ 'START TRANSACTION', 'ROLLBACK' ], $this->wpdb->sql );
		self::assertFalse( AbstractWpdbRepository::shared_transaction_is_open() );
	}

	public function test_commit_without_an_open_transaction_sends_nothing(): void {
		self::assertFalse( AbstractWpdbRepository::commit_shared_transaction() );
		self::assertFalse( AbstractWpdbRepository::rollback_shared_transaction() );
		self::assertSame( [], $this->wpdb->sql );
	}
}
