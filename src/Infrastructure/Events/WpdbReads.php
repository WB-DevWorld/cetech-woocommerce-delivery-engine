<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Events;

/**
 * `$wpdb` access that treats a database error as an error. `$wpdb` reports a failed read as an
 * empty result, which here would look like "nothing to send".
 */
trait WpdbReads {

	/**
	 * @return list<array<string, mixed>>
	 */
	private function rows( string $sql, mixed ...$args ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( [] === $args ? $sql : $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		$this->assert_no_error();

		return is_array( $rows ) ? array_values( $rows ) : [];
	}

	/** @return int Affected rows. */
	private function write( string $sql, mixed ...$args ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$affected = $wpdb->query( $wpdb->prepare( $sql, ...$args ) );
		if ( false === $affected ) {
			throw new \RuntimeException( 'The event store could not be written.' );
		}

		return (int) $affected;
	}

	private function assert_no_error(): void {
		global $wpdb;

		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'The event store could not be read.' );
		}
	}

	private static function utc( int $time ): string {
		return gmdate( 'Y-m-d H:i:s', $time );
	}
}
