<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\Idempotency;

/**
 * Idempotency records as non-autoloaded rows of the WordPress options table, through `$wpdb` only.
 *
 * The unique option_name key decides a race: `INSERT IGNORE` affects one row for the first caller
 * and none for the others. The option API is bypassed on purpose: `add_option()` updates an existing
 * row, and `get_option()` can be served by a stale persistent object cache. Nothing reads these rows
 * through the option API, so no cache needs clearing.
 */
final class WpdbIdempotencyStore implements IdempotencyStore {

	public const PREFIX = 'cetech_de_api_req_';

	public function __construct( private readonly ?object $wpdb = null ) {
	}

	public function claim( string $name, string $value ): bool {
		[ $db, $table ] = $this->db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return 1 === self::affected( $db->query( $db->prepare( "INSERT IGNORE INTO `{$table}` (option_name, option_value, autoload) VALUES (%s, %s, %s)", self::PREFIX . $name, $value, 'off' ) ) );
	}

	public function read( string $name ): ?string {
		[ $db, $table ] = $this->db();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$value = $db->get_var( $db->prepare( "SELECT option_value FROM `{$table}` WHERE option_name = %s LIMIT 1", self::PREFIX . $name ) );
		self::assert_no_error( $db );

		return null === $value ? null : (string) $value;
	}

	public function swap( string $name, string $expected, string $value ): bool {
		[ $db, $table ] = $this->db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return 1 === self::affected( $db->query( $db->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::PREFIX . $name, $expected ) ) );
	}

	public function release( string $name, string $expected ): void {
		[ $db, $table ] = $this->db();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::affected( $db->query( $db->prepare( "DELETE FROM `{$table}` WHERE option_name = %s AND option_value = %s", self::PREFIX . $name, $expected ) ) );
	}

	public function purge( string $before, int $limit ): void {
		[ $db, $table ] = $this->db();
		$pattern        = str_replace( '_', '!_', self::PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $db->get_results( $db->prepare( "SELECT option_id, option_value FROM `{$table}` WHERE option_name LIKE %s ESCAPE '!' AND option_value < %s ORDER BY option_id LIMIT %d", $pattern, $before, $limit ), defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		self::assert_no_error( $db );
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			// The value is compared again, so a record renewed since the read is kept.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::affected( $db->query( $db->prepare( "DELETE FROM `{$table}` WHERE option_id = %d AND option_value = %s", (int) $row['option_id'], (string) $row['option_value'] ) ) );
		}
	}

	/**
	 * @return array{0: object, 1: string}
	 */
	private function db(): array {
		$db    = $this->wpdb ?? ( $GLOBALS['wpdb'] ?? null );
		$table = is_object( $db ) && isset( $db->options ) && is_string( $db->options ) ? $db->options : '';
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_]{1,64}\z/D', $table ) ) {
			throw new \RuntimeException( 'Idempotency storage is unavailable.' );
		}

		return [ $db, $table ];
	}

	private static function affected( mixed $result ): int {
		if ( ! is_int( $result ) ) {
			throw new \RuntimeException( 'Idempotency storage did not answer.' );
		}

		return $result;
	}

	private static function assert_no_error( object $db ): void {
		if ( isset( $db->last_error ) && is_string( $db->last_error ) && '' !== $db->last_error ) {
			throw new \RuntimeException( 'Idempotency storage did not answer.' );
		}
	}
}
