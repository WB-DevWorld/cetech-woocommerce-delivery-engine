<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Domain\Operation\OperationSession;

/**
 * Reads the session isolation level and lock wait on both MariaDB and MySQL.
 *
 * MySQL 8.0 removed `tx_isolation`: reading it fails there, so every guarded checkout write was
 * refused. MySQL 8+ names it `transaction_isolation`. MariaDB keeps `tx_isolation` (and adds
 * `transaction_isolation` only from 11.1), so it is the name read there. The server version is a
 * variable, not a function, so the read stays inside the operation connection's allowlist.
 */
final class OperationSessionIsolation {

	/**
	 * @return array<string, mixed>|null Row with `isolation_level` and `lock_wait_seconds`, or null.
	 */
	public static function read( OperationSession $session ): ?array {
		$server = $session->get_row( 'SELECT @@version AS server_version' );
		if ( ! is_array( $server ) || ! is_string( $server['server_version'] ?? null ) || '' === $server['server_version'] ) {
			return null;
		}
		$variable = self::isolation_variable( $server['server_version'] );
		$row      = $session->get_row( "SELECT @@SESSION.{$variable} AS isolation_level, @@SESSION.innodb_lock_wait_timeout AS lock_wait_seconds" );

		return is_array( $row ) ? $row : null;
	}

	/** `transaction_isolation` on MySQL 8+, `tx_isolation` on MariaDB and older MySQL. */
	public static function isolation_variable( string $server_version ): string {
		if ( false !== stripos( $server_version, 'mariadb' ) ) {
			return 'tx_isolation';
		}

		return 1 === preg_match( '/\A([0-9]+)\./', $server_version, $match ) && (int) $match[1] >= 8
			? 'transaction_isolation'
			: 'tx_isolation';
	}
}
