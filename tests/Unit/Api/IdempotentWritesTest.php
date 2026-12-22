<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\ApiWriteRefusal;
use CetechDeliveryEngine\Application\Api\ApiWriteResult;
use CetechDeliveryEngine\Application\Api\Idempotency\IdempotencyStore;
use CetechDeliveryEngine\Application\Api\Idempotency\IdempotentWrites;
use CetechDeliveryEngine\Application\Api\Idempotency\WpdbIdempotencyStore;
use CetechDeliveryEngine\Tests\Support\Rest\InMemoryIdempotencyStore;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use CetechDeliveryEngine\Tests\Support\Rest\SqliteWpdb;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * DE-API-005: one key, one write. The same rules run on the in-memory store and on the real
 * `$wpdb` store over SQLite.
 */
final class IdempotentWritesTest extends RestTestCase {

	private const KEY = 'erp-dn-000123';

	private int $now = 1_800_000_000;

	private int $runs = 0;

	/**
	 * @return iterable<string, array{0: \Closure(): IdempotencyStore}>
	 */
	public static function stores(): iterable {
		yield 'in memory' => [ static fn (): IdempotencyStore => new InMemoryIdempotencyStore() ];
		yield 'wpdb' => [ static fn (): IdempotencyStore => new WpdbIdempotencyStore( self::database() ) ];
	}

	#[DataProvider( 'stores' )]
	public function test_a_repeat_gets_the_first_answer_and_runs_nothing( \Closure $store ): void {
		$writes = $this->writes( $store() );
		$first  = $writes->run( 3, 'op', self::KEY, [ 'id' => 1, 'status' => 'x' ], $this->write( 201 ) );
		$again  = $writes->run( 3, 'op', self::KEY, [ 'status' => 'x', 'id' => 1 ], $this->write( 500 ) );

		self::assertSame( [ 201, [ 'run' => 1, 'name' => "Ama's £5 \\ 100%s" ], false ], [ $first->status, $first->body, $first->replayed ] );
		self::assertSame( [ 201, $first->body, true ], [ $again->status, $again->body, $again->replayed ] );
		self::assertSame( 1, $this->runs );
	}

	#[DataProvider( 'stores' )]
	public function test_the_same_key_for_another_request_is_refused( \Closure $store ): void {
		$writes = $this->writes( $store() );
		$writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], $this->write() );

		self::assertSame( ApiWriteRefusal::IDEMPOTENCY_KEY_REUSED, $this->refusal( fn () => $writes->run( 3, 'op', self::KEY, [ 'id' => 2 ], $this->write() ) )->error_code );
		self::assertSame( ApiWriteRefusal::IDEMPOTENCY_KEY_REUSED, $this->refusal( fn () => $writes->run( 3, 'other', self::KEY, [ 'id' => 1 ], $this->write() ) )->error_code );
		self::assertSame( 1, $this->runs );
	}

	#[DataProvider( 'stores' )]
	public function test_keys_of_two_users_never_meet( \Closure $store ): void {
		$writes = $this->writes( $store() );
		$writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], $this->write() );
		$other = $writes->run( 4, 'op', self::KEY, [ 'id' => 1 ], $this->write() );

		self::assertFalse( $other->replayed );
		self::assertSame( 2, $this->runs );
	}

	#[DataProvider( 'stores' )]
	public function test_a_repeat_while_the_first_runs_is_told_to_wait( \Closure $store ): void {
		$writes  = $this->writes( $store() );
		$refused = null;
		$writes->run(
			3,
			'op',
			self::KEY,
			[ 'id' => 1 ],
			function () use ( $writes, &$refused ): ApiWriteResult {
				$refused = $this->refusal( fn () => $writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], $this->write() ) );

				return new ApiWriteResult( 200, [] );
			}
		);

		self::assertSame( ApiWriteRefusal::REQUEST_IN_PROGRESS, $refused?->error_code );
		self::assertSame( [ 'retry_after' => 5 ], $refused?->facts );
		self::assertSame( 0, $this->runs );
	}

	#[DataProvider( 'stores' )]
	public function test_a_claim_whose_process_died_is_taken_over_after_the_lease( \Closure $store ): void {
		$store  = $store();
		$writes = $this->writes( $store );
		$dead   = null;
		$writes->run(
			3,
			'op',
			self::KEY,
			[ 'id' => 1 ],
			function () use ( $writes, &$dead ): ApiWriteResult {
				$this->now += IdempotentWrites::LEASE_SECONDS - 1;
				self::assertSame( ApiWriteRefusal::REQUEST_IN_PROGRESS, $this->refusal( fn () => $writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], $this->write() ) )->error_code );
				$this->now += 1;
				$dead       = $writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], $this->write( 201 ) );

				return new ApiWriteResult( 200, [ 'late' => true ] );
			}
		);

		self::assertSame( 1, $this->runs );
		self::assertFalse( $dead?->replayed );
		$replay = $writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], $this->write() );
		self::assertSame( [ 201, true ], [ $replay->status, $replay->replayed ], 'The late first process does not overwrite the answer of the one that took over.' );
	}

	#[DataProvider( 'stores' )]
	public function test_a_refused_or_failed_write_frees_the_key( \Closure $store ): void {
		$writes = $this->writes( $store() );
		self::assertSame( ApiWriteRefusal::STATUS_CONFLICT, $this->refusal( static fn () => $writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], static fn () => throw new ApiWriteRefusal( ApiWriteRefusal::STATUS_CONFLICT ) ) )->error_code );
		try {
			$writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], static fn () => throw new \DomainException( 'boom' ) );
			self::fail( 'The failure must reach the caller.' );
		} catch ( \DomainException ) {
			self::assertFalse( $writes->run( 3, 'op', self::KEY, [ 'id' => 9 ], $this->write() )->replayed );
		}
		self::assertSame( 1, $this->runs );
	}

	#[DataProvider( 'stores' )]
	public function test_an_answer_expires_after_the_retention_and_the_key_is_new_again( \Closure $store ): void {
		$writes = $this->writes( $store() );
		$writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], $this->write() );
		$this->now += IdempotentWrites::RETENTION_SECONDS - 1;
		self::assertTrue( $writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], $this->write() )->replayed );
		$this->now += 1;
		self::assertFalse( $writes->run( 3, 'op', self::KEY, [ 'id' => 2 ], $this->write() )->replayed );
		self::assertSame( 2, $this->runs );
	}

	public function test_malformed_keys_are_refused_before_anything_runs(): void {
		$store  = new InMemoryIdempotencyStore();
		$writes = $this->writes( $store );
		foreach ( [ null, '', 'short', '-leading-dash', 'has space in it', "newline-at-end\n", 'ünïcödé-key-1', str_repeat( 'a', 129 ) ] as $key ) {
			self::assertSame( ApiWriteRefusal::INVALID_IDEMPOTENCY_KEY, $this->refusal( fn () => $writes->run( 3, 'op', $key, [], $this->write() ) )->error_code );
		}
		self::assertSame( [ 0, [] ], [ $this->runs, $store->records ] );
		foreach ( [ 'abcdefgh', str_repeat( 'a', 128 ), 'DN:2026.12_21-1' ] as $key ) {
			self::assertFalse( $writes->run( 3, 'op', $key, [], $this->write() )->replayed );
		}
	}

	public function test_nothing_runs_when_the_key_cannot_be_claimed(): void {
		$store        = new InMemoryIdempotencyStore();
		$store->fails = true;
		try {
			$this->writes( $store )->run( 3, 'op', self::KEY, [], $this->write() );
			self::fail( 'A write must not run unprotected.' );
		} catch ( \RuntimeException $error ) {
			self::assertNotInstanceOf( ApiWriteRefusal::class, $error );
		}
		self::assertSame( 0, $this->runs );
	}

	public function test_a_done_write_is_answered_even_when_the_answer_cannot_be_stored(): void {
		$store  = new InMemoryIdempotencyStore();
		$result = $this->writes( $store )->run(
			3,
			'op',
			self::KEY,
			[],
			static function () use ( $store ): ApiWriteResult {
				$store->fails = true;

				return new ApiWriteResult( 201, [ 'done' => true ] );
			}
		);

		self::assertSame( [ 201, [ 'done' => true ] ], [ $result->status, $result->body ] );
	}

	public function test_an_unreadable_record_stops_the_write(): void {
		$store = new InMemoryIdempotencyStore();
		$this->writes( $store )->run( 3, 'op', self::KEY, [], $this->write() );
		$store->records = array_map( static fn (): string => 'damaged', $store->records );

		$this->expectException( \RuntimeException::class );
		$this->writes( $store )->run( 3, 'op', self::KEY, [], $this->write() );
	}

	public function test_the_database_store_keeps_no_key_and_purges_only_its_own_expired_rows(): void {
		$db = self::database();
		$db->exec( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('blogname', '000000000001|shop', 'on'), ('cetech-de-api-req-x', '000000000001|{}', 'off')" );
		$writes = $this->writes( new WpdbIdempotencyStore( $db ) );
		$writes->run( 3, 'op', self::KEY, [ 'id' => 1 ], $this->write() );
		$rows = $db->get_results( "SELECT * FROM wp_options WHERE substr( option_name, 1, 18 ) = 'cetech_de_api_req_' AND autoload = 'off'" );
		self::assertCount( 1, $rows );
		self::assertStringNotContainsString( self::KEY, implode( '|', $rows[0] ) );
		self::assertLessThanOrEqual( 191, strlen( $rows[0]['option_name'] ) );

		$this->now += IdempotentWrites::RETENTION_SECONDS + 1;
		$writes->run( 3, 'op', 'another-key-1', [ 'id' => 1 ], $this->write() );
		$names = array_column( $db->get_results( 'SELECT option_name FROM wp_options' ), 'option_name' );
		self::assertCount( 3, $names );
		self::assertContains( 'blogname', $names );
		self::assertContains( 'cetech-de-api-req-x', $names );
		self::assertNotContains( $rows[0]['option_name'], $names );
	}

	public function test_a_purge_is_bounded(): void {
		$db    = self::database();
		$store = new WpdbIdempotencyStore( $db );
		for ( $n = 0; $n < 30; $n++ ) {
			$store->claim( 'old-' . $n, '000000000001|{}' );
		}
		$store->purge( '000000000002', 20 );

		self::assertSame( 10, (int) $db->get_var( 'SELECT COUNT(*) FROM wp_options' ) );
	}

	public function test_a_database_that_cannot_answer_never_looks_like_a_claim(): void {
		$failing = self::database();
		$failing->exec( 'DROP TABLE wp_options' );
		foreach ( [ $failing, new \stdClass() ] as $db ) {
			try {
				( new WpdbIdempotencyStore( $db ) )->claim( 'x', 'y' );
				self::fail( 'A failed claim must throw.' );
			} catch ( \RuntimeException $error ) {
				self::assertStringContainsString( 'Idempotency storage', $error->getMessage() );
			}
		}
	}

	private static function database(): SqliteWpdb {
		$db = new SqliteWpdb();
		$db->exec( "CREATE TABLE wp_options (option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name VARCHAR(191) NOT NULL UNIQUE, option_value TEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );

		return $db;
	}

	private function writes( IdempotencyStore $store ): IdempotentWrites {
		return new IdempotentWrites( $store, fn (): int => $this->now );
	}

	/** @return \Closure(): ApiWriteResult */
	private function write( int $status = 200 ): \Closure {
		return function () use ( $status ): ApiWriteResult {
			return new ApiWriteResult( $status, [ 'run' => ++$this->runs, 'name' => "Ama's £5 \\ 100%s" ] );
		};
	}

	private function refusal( \Closure $call ): ApiWriteRefusal {
		try {
			$call();
		} catch ( ApiWriteRefusal $refusal ) {
			return $refusal;
		}
		self::fail( 'The write must be refused.' );
	}
}
