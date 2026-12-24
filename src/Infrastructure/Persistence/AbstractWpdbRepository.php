<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Domain\Enum\RecordStatus;

/**
 * Shared helpers for wpdb-backed configuration repositories.
 */
abstract class AbstractWpdbRepository {

	protected const SAVE_NOT_IMPLEMENTED_MESSAGE = 'Repository save() is not implemented until Phase 2B CRUD.';

	protected static int $transaction_depth = 0;

	protected static bool $transaction_cleanup_failed = false;

	protected static string $transaction_cause = '';

	protected static string $transaction_cleanup_error = '';

	/** @var null|callable(string):void */
	private static $qualification_probe = null;

	public static function set_qualification_probe( ?callable $probe ): void {
		self::$qualification_probe = $probe;
	}

	public static function reset_transaction_state(): void {
		self::$transaction_depth          = 0;
		self::$transaction_cleanup_failed = false;
		self::$transaction_cause          = '';
		self::$transaction_cleanup_error  = '';
		self::$qualification_probe        = null;
	}

	protected static function probe_transaction( string $phase ): void {
		if ( null !== self::$qualification_probe ) {
			( self::$qualification_probe )( $phase );
		}
	}

	protected function transaction_is_open(): bool {
		return self::$transaction_depth > 0;
	}

	protected function open_owned_transaction(): bool {
		global $wpdb;

		if ( self::$transaction_cleanup_failed ) {
			return false;
		}
		if ( self::$transaction_depth > 0 ) {
			++self::$transaction_depth;

			return true;
		}
		$started = $wpdb->query( 'START TRANSACTION' );
		if ( false === $started ) {
			return false;
		}
		self::$transaction_depth = 1;

		return true;
	}

	protected function commit_owned_transaction(): bool {
		global $wpdb;

		if ( self::$transaction_cleanup_failed ) {
			return false;
		}
		if ( self::$transaction_depth > 1 ) {
			--self::$transaction_depth;

			return true;
		}
		if ( 1 !== self::$transaction_depth ) {
			return true;
		}
		$committed = $wpdb->query( 'COMMIT' );
		if ( false === $committed ) {
			return false;
		}
		self::$transaction_depth = 0;

		return true;
	}

	protected function remember_transaction_cause( string $cause ): void {
		self::$transaction_cause = trim( $cause );
	}

	protected function throw_if_transaction_unresolved(): void {
		if ( ! self::$transaction_cleanup_failed ) {
			return;
		}

		throw new \RuntimeException( $this->unresolved_transaction_message() );
	}

	/**
	 * End the shared session before another callback can start a transaction on it.
	 * Metadata is cleared only after close succeeds. A failed close stays unresolved
	 * and the handle is quarantined so a later START cannot implicit-commit.
	 */
	protected function abandon_unresolved_connection(): void {
		global $wpdb;

		if ( ! self::$transaction_cleanup_failed || ! is_object( $wpdb ) ) {
			return;
		}
		$closed = method_exists( $wpdb, 'close' ) && true === $wpdb->close();
		if ( $closed ) {
			self::$transaction_depth          = 0;
			self::$transaction_cleanup_failed = false;
			self::$transaction_cause          = '';
			self::$transaction_cleanup_error  = '';

			return;
		}
		if ( method_exists( $wpdb, 'quarantine_failed_connection' ) ) {
			$wpdb->quarantine_failed_connection();
		}
		if ( property_exists( $wpdb, 'dbh' ) ) {
			$wpdb->dbh = null;
		}
		if ( property_exists( $wpdb, 'ready' ) ) {
			$wpdb->ready = false;
		}
		if ( property_exists( $wpdb, 'has_connected' ) ) {
			$wpdb->has_connected = false;
		}
	}

	protected function unresolved_transaction_message(): string {
		$cause   = self::$transaction_cause;
		$cleanup = self::$transaction_cleanup_error;
		$message = 'Bulk item write failed.';
		if ( '' !== $cause ) {
			$message .= ' ' . $cause;
		}
		$message .= ' Rollback also failed.';
		if ( '' !== $cleanup && ! str_contains( $message, $cleanup ) ) {
			$message .= ' ' . $cleanup;
		}

		return $message;
	}

	public static function shared_transaction_is_open(): bool {
		return self::$transaction_depth > 0;
	}

	/**
	 * Depth-aware START for code that keeps its own try/COMMIT/ROLLBACK shape.
	 *
	 * Inside an open shared transaction it only joins it: a second START TRANSACTION would make
	 * MySQL commit the outer transaction silently. Only the outermost caller sends START, COMMIT
	 * and ROLLBACK; a joined caller that fails must rethrow so the owner rolls back.
	 */
	public static function begin_shared_transaction(): bool {
		global $wpdb;

		if ( self::$transaction_depth > 0 ) {
			++self::$transaction_depth;

			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! is_object( $wpdb ) || false === $wpdb->query( 'START TRANSACTION' ) ) {
			return false;
		}
		self::$transaction_depth = 1;

		return true;
	}

	/** Pairs with begin_shared_transaction(): COMMIT only when this caller opened the transaction. */
	public static function commit_shared_transaction(): bool {
		global $wpdb;

		if ( self::$transaction_depth > 1 ) {
			--self::$transaction_depth;

			return true;
		}
		if ( 1 !== self::$transaction_depth ) {
			return false;
		}
		self::$transaction_depth = 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return is_object( $wpdb ) && false !== $wpdb->query( 'COMMIT' );
	}

	/** Pairs with begin_shared_transaction(): ROLLBACK only when this caller opened the transaction. */
	public static function rollback_shared_transaction(): bool {
		global $wpdb;

		if ( self::$transaction_depth > 1 ) {
			--self::$transaction_depth;

			return true;
		}
		if ( 1 !== self::$transaction_depth ) {
			return false;
		}
		self::$transaction_depth = 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return is_object( $wpdb ) && false !== $wpdb->query( 'ROLLBACK' );
	}

	/**
	 * One local completion boundary shared with any later statement on this connection.
	 * A known failure rolls back only when this call opened the transaction.
	 * A rejected commit is left unresolved and is not described as a rollback.
	 *
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	public static function run_shared_unit( callable $work ): mixed {
		global $wpdb;

		if ( self::$transaction_cleanup_failed ) {
			throw new \RuntimeException( 'Save outcome could not be confirmed.' );
		}

		$owned = 0 === self::$transaction_depth;
		if ( $owned ) {
			$started = is_object( $wpdb ) ? $wpdb->query( 'START TRANSACTION' ) : false;
			if ( false === $started ) {
				$detail = is_object( $wpdb ) ? trim( (string) $wpdb->last_error ) : 'The database connection is not ready.';
				throw new \RuntimeException( 'Settings were not saved. ' . $detail );
			}
			self::$transaction_depth = 1;
		} else {
			++self::$transaction_depth;
		}

		try {
			$result = $work();
		} catch ( \Throwable $exception ) {
			if ( ! $owned ) {
				throw $exception;
			}
			$rolled = is_object( $wpdb ) && false !== $wpdb->query( 'ROLLBACK' );
			if ( ! $rolled ) {
				self::$transaction_cleanup_failed = true;
				self::$transaction_cause         = $exception->getMessage();
				self::$transaction_cleanup_error = is_object( $wpdb ) ? trim( (string) $wpdb->last_error ) : '';
				self::close_unresolved_connection();
				throw new \RuntimeException( 'Save outcome could not be confirmed.' );
			}
			self::$transaction_depth = 0;
			throw $exception;
		}

		if ( ! $owned ) {
			--self::$transaction_depth;

			return $result;
		}

		self::probe_transaction( 'before_owned_commit' );
		$committed = is_object( $wpdb ) && false !== $wpdb->query( 'COMMIT' );
		if ( ! $committed ) {
			$sent = is_object( $wpdb ) && method_exists( $wpdb, 'commit_was_sent' ) ? (bool) $wpdb->commit_was_sent() : true;
			if ( ! $sent ) {
				$rolled = is_object( $wpdb ) && false !== $wpdb->query( 'ROLLBACK' );
				if ( ! $rolled ) {
					self::$transaction_cleanup_failed = true;
					self::$transaction_cause         = 'COMMIT';
					self::$transaction_cleanup_error = is_object( $wpdb ) ? trim( (string) $wpdb->last_error ) : '';
					self::close_unresolved_connection();
					throw new \RuntimeException( 'Save outcome could not be confirmed.' );
				}
				self::$transaction_depth = 0;
				throw new \RuntimeException( 'Settings were not saved. The commit was not sent.' );
			}
			self::$transaction_cleanup_failed = true;
			self::$transaction_cause         = 'COMMIT';
			self::$transaction_cleanup_error = is_object( $wpdb ) ? trim( (string) $wpdb->last_error ) : '';
			self::close_unresolved_connection();
			throw new \RuntimeException( 'Save outcome could not be confirmed.' );
		}
		self::$transaction_depth = 0;

		return $result;
	}

	/**
	 * Open a new WordPress connection after an unresolved close.
	 *
	 * The retired object stays closed. Callers must not send the draft or the
	 * acknowledgement error through that object.
	 */
	public static function replace_closed_connection(): bool {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! property_exists( $wpdb, 'ready' ) || true === $wpdb->ready ) {
			return false;
		}
		if ( ! class_exists( \wpdb::class, false ) || ! defined( 'DB_USER' ) || ! defined( 'DB_PASSWORD' ) || ! defined( 'DB_NAME' ) || ! defined( 'DB_HOST' ) ) {
			return false;
		}

		$retired = $wpdb;
		$prefix  = isset( $retired->prefix ) && is_string( $retired->prefix ) && '' !== $retired->prefix
			? $retired->prefix
			: (string) ( $GLOBALS['table_prefix'] ?? 'wp_' );
		$wpdb    = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		if ( method_exists( $wpdb, 'set_prefix' ) ) {
			$wpdb->set_prefix( $prefix );
		}

		return $retired !== $wpdb && false === $retired->ready && '' !== (string) ( $wpdb->options ?? '' );
	}

	private static function close_unresolved_connection(): void {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return;
		}
		$closed = method_exists( $wpdb, 'close' ) && true === $wpdb->close();
		if ( $closed ) {
			self::$transaction_depth          = 0;
			self::$transaction_cleanup_failed = false;
			self::$transaction_cause          = '';
			self::$transaction_cleanup_error  = '';

			return;
		}
		if ( method_exists( $wpdb, 'quarantine_failed_connection' ) ) {
			$wpdb->quarantine_failed_connection();
		}
		if ( property_exists( $wpdb, 'dbh' ) ) {
			$wpdb->dbh = null;
		}
		if ( property_exists( $wpdb, 'ready' ) ) {
			$wpdb->ready = false;
		}
		if ( property_exists( $wpdb, 'has_connected' ) ) {
			$wpdb->has_connected = false;
		}
	}

	protected function rollback_owned_transaction(): bool {
		global $wpdb;

		if ( self::$transaction_depth < 1 ) {
			return ! self::$transaction_cleanup_failed;
		}
		$rolled = $wpdb->query( 'ROLLBACK' );
		if ( false === $rolled ) {
			self::$transaction_cleanup_failed = true;
			self::$transaction_cleanup_error  = trim( (string) $wpdb->last_error );

			return false;
		}
		self::$transaction_depth          = 0;
		self::$transaction_cleanup_failed = false;
		self::$transaction_cause          = '';
		self::$transaction_cleanup_error  = '';

		return true;
	}

	abstract protected function table_suffix(): string;

	protected function throw_save_not_implemented(): never {
		throw new \BadMethodCallException( self::SAVE_NOT_IMPLEMENTED_MESSAGE );
	}

	protected function table_name(): string {
		return TableNames::for( $this->table_suffix() );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function fetch_row_by_id( int $id ): ?array {
		global $wpdb;

		$table = $this->table_name();
		$sql   = "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function fetch_row_by_code( string $code ): ?array {
		global $wpdb;

		$table = $this->table_name();
		$sql   = "SELECT * FROM `{$table}` WHERE internal_code = %s LIMIT 1";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $code ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array<string, mixed> $criteria
	 *
	 * @return list<array<string, mixed>>
	 */
	protected function fetch_list( array $criteria = [], int $limit = 100 ): array {
		global $wpdb;

		$table = $this->table_name();
		$where = '1=1';
		$args  = [];

		if ( isset( $criteria['status'] ) ) {
			$where .= ' AND status = %s';
			$args[] = (string) $criteria['status'];
		}

		$sql = "SELECT * FROM `{$table}` WHERE {$where} ORDER BY id ASC LIMIT %d";
		$args[] = max( 1, min( 500, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Keyset page for complete iteration. $limit is the page size only — it does not
	 * cap the total matching set. Admin list() remains a separate bounded screen page.
	 *
	 * @param array<string, mixed> $criteria
	 *
	 * @return list<array<string, mixed>>
	 */
	public function page_after( int $after_id, int $limit = 100, array $criteria = [] ): array {
		global $wpdb;

		$table = $this->table_name();
		$where = 'id > %d';
		$args  = [ max( 0, $after_id ) ];

		if ( isset( $criteria['status'] ) ) {
			$where .= ' AND status = %s';
			$args[] = (string) $criteria['status'];
		}

		$sql    = "SELECT * FROM `{$table}` WHERE {$where} ORDER BY id ASC LIMIT %d";
		$args[] = max( 1, min( 250, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		return is_array( $rows ) ? $rows : [];
	}

	protected function mark_inactive( int $id ): bool {
		$existing = $this->fetch_row_by_id( $id );

		if ( null === $existing ) {
			return false;
		}

		if ( RecordStatus::Inactive->value === (string) ( $existing['status'] ?? '' ) ) {
			return true;
		}

		return $this->set_status( $id, RecordStatus::Inactive->value );
	}

	protected function set_status( int $id, string $status ): bool {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->update(
			$table,
			[
				'status'     => $status,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			return false;
		}

		if ( 0 === $updated ) {
			$row = $this->fetch_row_by_id( $id );

			return null !== $row && (string) ( $row['status'] ?? '' ) === $status;
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>         $formats
	 */
	protected function insert_row( array $row, array $formats ): int {
		global $wpdb;

		[ $row, $formats ] = $this->without_nulls( $row, $formats );
		$table             = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert( $table, $row, $formats );

		if ( false === $inserted ) {
			return 0;
		}

		$insert_id = (int) $wpdb->insert_id;

		return $insert_id > 0 ? $insert_id : 0;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>         $formats
	 */
	protected function update_row( int $id, array $row, array $formats ): bool {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->update(
			$table,
			$row,
			[ 'id' => $id ],
			$formats,
			[ '%d' ]
		);

		if ( false === $updated ) {
			return false;
		}

		if ( 0 === $updated ) {
			return null !== $this->fetch_row_by_id( $id );
		}

		return true;
	}

	public function count_all(): int {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
	}

	protected function delete_row_by_id( int $id ): bool {
		global $wpdb;

		if ( $id <= 0 ) {
			return false;
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );

		return false !== $deleted && $deleted > 0;
	}

	protected function count_where( string $column, int $value ): int {
		global $wpdb;

		if ( $value <= 0 ) {
			return 0;
		}

		$table = $this->table_name();
		$sql   = "SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = %d";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $value ) );
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>         $formats
	 * @return array{0: array<string, mixed>, 1: list<string>}
	 */
	private function without_nulls( array $row, array $formats ): array {
		$clean = [];
		$fmt   = [];
		$index = 0;
		foreach ( $row as $key => $value ) {
			if ( null !== $value ) {
				$clean[ $key ] = $value;
				$fmt[]         = $formats[ $index ] ?? '%s';
			}
			++$index;
		}

		return [ $clean, $fmt ];
	}
}
