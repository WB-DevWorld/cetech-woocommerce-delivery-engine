<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Core\Versioning;

/**
 * MySQL/MariaDB named lock (`GET_LOCK`), scoped to the site's table prefix.
 *
 * - It waits 0 seconds: a request that does not get the lock skips the upgrade and serves on the
 *   current schema; the holder finishes it.
 * - The server releases a named lock when the connection ends, so a request that dies mid-upgrade
 *   never leaves the site locked.
 * - Without a real WordPress database object (tests, very early loads) it does not lock, which is
 *   the behaviour before the lock existed.
 */
final class WpdbMigrationLock implements MigrationLock {

	private bool $held = false;

	public function acquire(): bool {
		$wpdb = $this->wpdb();
		if ( null === $wpdb ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->name( $wpdb ) ) );
		if ( '1' === (string) $result ) {
			$this->held = true;

			return true;
		}

		// '0': another request is upgrading now. NULL (lock error) is treated the same way: skipping
		// one request is safe, and a later request retries.
		return false;
	}

	public function release(): void {
		$wpdb = $this->wpdb();
		if ( ! $this->held || null === $wpdb ) {
			return;
		}
		$this->held = false;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name( $wpdb ) ) );
	}

	private function wpdb(): ?\wpdb {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		return class_exists( \wpdb::class, false ) && $wpdb instanceof \wpdb ? $wpdb : null;
	}

	/** Named locks are server-wide: the name binds the database and prefix, within MySQL's 64 characters. */
	private function name( \wpdb $wpdb ): string {
		$prefix   = is_string( $wpdb->prefix ?? null ) ? $wpdb->prefix : 'wp_';
		$database = defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : '';

		return 'cetech_de_migrate_' . substr( hash( 'sha256', $database . '|' . $prefix ), 0, 32 );
	}
}
