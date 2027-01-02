<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\EmergencyPause;

use CetechDeliveryEngine\Infrastructure\Persistence\PageReadReuse;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStorageException;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStore;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStoredRow;
use CetechDeliveryEngine\Infrastructure\Persistence\EmergencyControlStore;

/**
 * The checkout pause option through `$wpdb` only.
 *
 * Portable SQL: one indexed SELECT by option name, `INSERT IGNORE` for the first row and an
 * `UPDATE … WHERE option_name = %s AND option_value = %s` compare-and-swap whose affected-row count
 * decides the race. No session variables, index hints, locking reads or separate connection.
 * The option API is bypassed on purpose: `get_option()` can be served by a stale persistent
 * object cache, and `update_option()` has no compare-and-swap.
 */
final class WpdbEmergencyPauseStore implements EmergencyPauseStore {

	public const OPTION_NAME = EmergencyControlStore::OPTION_NAME;

	/** @var \Closure(string, string): mixed|null */
	private ?\Closure $cache_delete;

	public function __construct( private ?object $wpdb = null, ?callable $cache_delete = null ) {
		$this->cache_delete = null === $cache_delete ? null : \Closure::fromCallable( $cache_delete );
	}

	public function read(): ?EmergencyPauseStoredRow {
		$db    = $this->db();
		$table = $this->table( $db );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $db->prepare( "SELECT option_id, option_value FROM `{$table}` WHERE option_name = %s LIMIT 1", self::OPTION_NAME );
		// Only while a page is shown: adding to the cart, checking out and paying close the reuse and ask again.
		$reuse = null === $this->wpdb && PageReadReuse::is_open();
		$known = $reuse && PageReadReuse::remembers( $sql );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$row = $reuse ? PageReadReuse::row( $sql ) : $db->get_row( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! $known && '' !== self::last_error( $db ) ) {
			throw new EmergencyPauseStorageException();
		}
		if ( null === $row ) {
			return null;
		}
		if ( ! is_array( $row ) || ! is_string( $row['option_value'] ?? null ) ) {
			throw new EmergencyPauseStorageException();
		}

		return new EmergencyPauseStoredRow( self::positive_id( $row['option_id'] ?? null ), $row['option_value'] );
	}

	public function insert( string $value ): bool {
		$db    = $this->db();
		$table = $this->table( $db );
		// The unique option_name key turns a concurrent first write into zero affected rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$result = $db->query( $db->prepare( "INSERT IGNORE INTO `{$table}` (option_name, option_value, autoload) VALUES (%s, %s, %s)", self::OPTION_NAME, $value, 'off' ) );

		return self::affected_one( $result );
	}

	public function compare_and_swap( string $expected, string $value ): bool {
		if ( $expected === $value ) {
			return false;
		}
		$db    = $this->db();
		$table = $this->table( $db );
		// The stored value carries the revision, so equal bytes mean an unchanged revision.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$result = $db->query( $db->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::OPTION_NAME, $expected ) );

		return self::affected_one( $result );
	}

	public function invalidate(): void {
		foreach ( [ self::OPTION_NAME, 'alloptions', 'notoptions' ] as $key ) {
			if ( null !== $this->cache_delete ) {
				( $this->cache_delete )( $key, 'options' );
			} elseif ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $key, 'options' );
			}
		}
	}

	private function db(): object {
		$db = $this->wpdb ?? ( $GLOBALS['wpdb'] ?? null );
		if ( ! is_object( $db ) || ! method_exists( $db, 'prepare' ) || ! method_exists( $db, 'get_row' ) || ! method_exists( $db, 'query' ) ) {
			throw new EmergencyPauseStorageException();
		}

		return $db;
	}

	private function table( object $db ): string {
		$table = isset( $db->options ) && is_string( $db->options ) ? $db->options : '';
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_]{1,64}\z/D', $table ) ) {
			throw new EmergencyPauseStorageException();
		}

		return $table;
	}

	private static function affected_one( mixed $result ): bool {
		if ( false === $result || ( ! is_int( $result ) && ! is_bool( $result ) ) ) {
			throw new EmergencyPauseStorageException();
		}

		return 1 === $result;
	}

	private static function last_error( object $db ): string {
		return isset( $db->last_error ) && is_string( $db->last_error ) ? $db->last_error : '';
	}

	private static function positive_id( mixed $value ): int {
		if ( is_int( $value ) && $value > 0 ) {
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]{0,18}\z/D', $value ) && ( strlen( $value ) < 19 || strcmp( $value, (string) PHP_INT_MAX ) <= 0 ) ) {
			return (int) $value;
		}

		throw new EmergencyPauseStorageException();
	}
}
