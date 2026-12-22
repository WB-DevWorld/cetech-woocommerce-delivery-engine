<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support;

use CetechDeliveryEngine\Infrastructure\WordPress\OperationConnectionMysqliTransport;

/**
 * Names that differ between MariaDB and MySQL 8, so one real-database proof runs on both.
 *
 * Only the spelling changes here. Callers keep the same expectations on both servers.
 *
 * - `innodb_snapshot_isolation` exists only on MariaDB. MySQL has no such mode: its REPEATABLE READ
 *   locking reads always see the latest committed row, which is what the variable set to 0 means.
 * - MySQL 8 removed `tx_isolation`, `INNODB_LOCKS` and `INNODB_LOCK_WAITS`. The lock tables moved to
 *   `performance_schema.data_locks` and `performance_schema.data_lock_waits`.
 */
final class RealDatabaseDialect {

	/** Reported in place of a value when the server has no snapshot-isolation mode at all. */
	public const NO_SNAPSHOT_ISOLATION_MODE = 'no-such-mode';

	public static function is_mariadb( \mysqli $database ): bool {
		return false !== stripos( (string) self::scalar( $database, 'SELECT VERSION()' ), 'mariadb' );
	}

	/** True when the server has the switch. MariaDB must have it; a MariaDB without it is refused. */
	public static function has_snapshot_isolation_switch( \mysqli $database ): bool {
		$present = null !== self::scalar( $database, "SHOW GLOBAL VARIABLES LIKE 'innodb_snapshot_isolation'" );
		if ( ! $present && self::is_mariadb( $database ) ) {
			throw new \RuntimeException( 'This MariaDB has no innodb_snapshot_isolation; the proof needs it.' );
		}

		return $present;
	}

	/**
	 * Puts a disposable owner connection in the requested mode, or refuses.
	 *
	 * A server without the switch can only honour 0, because that is its fixed behaviour.
	 */
	public static function set_snapshot_isolation( OperationConnectionMysqliTransport $native, int $value ): bool {
		$switch = $native->execute( "SHOW GLOBAL VARIABLES LIKE 'innodb_snapshot_isolation'" );
		if ( ! $switch->acknowledged ) {
			return false;
		}
		if ( [] !== $switch->rows ) {
			return $native->execute( 'SET SESSION innodb_snapshot_isolation=' . $value )->acknowledged;
		}
		$version = $native->execute( 'SELECT VERSION() AS version' );

		return 0 === $value
			&& $version->acknowledged
			&& isset( $version->rows[0]['version'] )
			&& false === stripos( (string) $version->rows[0]['version'], 'mariadb' );
	}

	/** Session read of `isolation_level`, `snapshot_isolation` and `lock_wait_seconds`, plus any extra columns. */
	public static function runtime_sql( \mysqli $database, string $extra = '' ): string {
		$isolation = self::is_mariadb( $database ) ? 'tx_isolation' : 'transaction_isolation';
		$snapshot  = self::has_snapshot_isolation_switch( $database )
			? '@@SESSION.innodb_snapshot_isolation'
			: "'" . self::NO_SNAPSHOT_ISOLATION_MODE . "'";

		return "SELECT @@SESSION.{$isolation} AS isolation_level, {$snapshot} AS snapshot_isolation, @@SESSION.innodb_lock_wait_timeout AS lock_wait_seconds" . ( '' === $extra ? '' : ', ' . $extra );
	}

	/** What `snapshot_isolation` must read when the mode is off on this server. */
	public static function snapshot_isolation_off( \mysqli $database ): string {
		return self::has_snapshot_isolation_switch( $database ) ? '0' : self::NO_SNAPSHOT_ISOLATION_MODE;
	}

	/**
	 * Counts InnoDB lock waits held up by one connection, optionally narrowed to the waiting
	 * connection and to the exact table and index of the requested lock.
	 */
	public static function lock_wait_sql( \mysqli $database, int $blocker, ?int $waiter = null, ?string $table = null, ?string $index = null ): string {
		foreach ( [ $table, $index ] as $name ) {
			if ( null !== $name && 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $name ) ) {
				throw new \InvalidArgumentException( 'Unsafe lock-wait identifier.' );
			}
		}
		$mariadb = self::is_mariadb( $database );
		$sql     = $mariadb
			? 'SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_LOCKS l ON l.lock_id=w.requested_lock_id JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id'
			: 'SELECT COUNT(*) FROM performance_schema.data_lock_waits w JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID AND l.ENGINE=w.ENGINE JOIN information_schema.INNODB_TRX r ON r.trx_id=w.REQUESTING_ENGINE_TRANSACTION_ID JOIN information_schema.INNODB_TRX b ON b.trx_id=w.BLOCKING_ENGINE_TRANSACTION_ID';
		$sql    .= " WHERE b.trx_mysql_thread_id={$blocker} AND r.trx_state='LOCK WAIT'";
		if ( null !== $waiter ) {
			$sql .= " AND r.trx_mysql_thread_id={$waiter}";
		}
		if ( null !== $table ) {
			$sql .= $mariadb ? " AND l.lock_table=CONCAT('`',DATABASE(),'`.`{$table}`')" : " AND l.OBJECT_SCHEMA=DATABASE() AND l.OBJECT_NAME='{$table}'";
		}
		if ( null !== $index ) {
			$sql .= $mariadb ? " AND l.lock_index='{$index}'" : " AND l.INDEX_NAME='{$index}'";
		}

		return $sql;
	}

	/**
	 * Lets one fixture connection create WordPress's own tables, which use zero-date defaults.
	 *
	 * MySQL 8 refuses those by default. WordPress removes the same modes from its connection
	 * (`wpdb::set_sql_mode()`), so this matches a live site. Every other mode stays on.
	 */
	public static function allow_wordpress_zero_dates( \mysqli $database ): void {
		$modes = array_diff( explode( ',', (string) self::scalar( $database, 'SELECT @@SESSION.sql_mode' ) ), [ 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE' ] );
		if ( ! $database->query( "SET SESSION sql_mode='" . $database->real_escape_string( implode( ',', $modes ) ) . "'" ) ) {
			throw new \RuntimeException( 'Disposable database mode setup failed.' );
		}
	}

	private static function scalar( \mysqli $database, string $sql ): mixed {
		$result = $database->query( $sql );
		if ( ! $result instanceof \mysqli_result ) {
			throw new \RuntimeException( 'Disposable database dialect read failed.' );
		}
		$row = $result->fetch_row();
		$result->free();

		return is_array( $row ) ? $row[0] : null;
	}
}
