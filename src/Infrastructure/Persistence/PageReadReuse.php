<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

/**
 * Lets one page view answer the same delivery-setting query once.
 *
 * Closed by default: every caller then reads the database as before. It is opened only for a shopper's page
 * view (see PageReadReuseWindow), and closes for good as soon as the request adds to the cart, checks out or pays.
 * The key is the whole prepared statement, so an answer is only ever given to the same question.
 */
final class PageReadReuse {
	private const MAX_STATEMENTS = 500;

	private static bool $open = false;

	/** @var array<string, list<array<string, mixed>>> */
	private static array $rows = [];

	public static function open(): void {
		self::$open = true;
	}

	public static function close(): void {
		self::$open = false;
		self::$rows = [];
	}

	/** A write may change any answer, so all are forgotten. */
	public static function forget(): void {
		self::$rows = [];
	}

	public static function is_open(): bool {
		return self::$open;
	}

	public static function remembers( string $sql ): bool {
		return self::$open && isset( self::$rows[ $sql ] );
	}

	/** Same answer as $wpdb->get_results( $sql, ARRAY_A ). A failed read is never kept. */
	public static function results( string $sql ): mixed {
		global $wpdb;

		if ( self::$open && isset( self::$rows[ $sql ] ) ) {
			return self::$rows[ $sql ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		if ( self::$open && is_array( $rows ) && '' === (string) $wpdb->last_error && count( self::$rows ) < self::MAX_STATEMENTS ) {
			self::$rows[ $sql ] = $rows;
		}

		return $rows;
	}

	/** Same answer as $wpdb->get_row( $sql, ARRAY_A ), for a statement that asks for one row. */
	public static function row( string $sql ): mixed {
		global $wpdb;

		if ( ! self::$open ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			return $wpdb->get_row( $sql, ARRAY_A );
		}

		$rows = self::results( $sql );

		return is_array( $rows ) ? ( $rows[0] ?? null ) : null;
	}
}
