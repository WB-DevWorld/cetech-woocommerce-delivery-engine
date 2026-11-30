<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\Shipments;

use CetechDeliveryEngine\Infrastructure\Persistence\ShipmentSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;

/**
 * The changed-since ordering over the shipments table through `$wpdb` (SELECT only).
 *
 * It reads the `id` and `updated_at` columns and nothing else. Without an `(updated_at, id)` index
 * the database sorts the matching rows; the index is requested from the lead (schema is central).
 */
final class WpdbShipmentChangeFeed implements ShipmentChangeFeed {

	public const MAX_LIMIT = 101;

	public function count( ?string $since ): int {
		global $wpdb;

		$table = TableNames::for( ShipmentSchema::SHIPMENTS_SUFFIX );
		if ( null === $since ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		}
		self::assert_since( $since );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE `updated_at` >= %s", $since ) );
	}

	public function positions( ?string $since, ?ShipmentChangeCursor $after, int $offset, int $limit ): array {
		global $wpdb;

		$limit  = max( 1, min( self::MAX_LIMIT, $limit ) );
		$table  = TableNames::for( ShipmentSchema::SHIPMENTS_SUFFIX );
		$where  = [];
		$args   = [];
		if ( null !== $since ) {
			self::assert_since( $since );
			$where[] = '`updated_at` >= %s';
			$args[]  = $since;
		}
		if ( null !== $after ) {
			$where[] = '( `updated_at` > %s OR ( `updated_at` = %s AND `id` > %d ) )';
			array_push( $args, $after->updated_at, $after->updated_at, $after->id );
		}
		$sql = "SELECT `id`, `updated_at` FROM `{$table}`"
			. ( [] === $where ? '' : ' WHERE ' . implode( ' AND ', $where ) )
			. ' ORDER BY `updated_at` ASC, `id` ASC LIMIT %d';
		$args[] = $limit;
		if ( null === $after ) {
			$sql   .= ' OFFSET %d';
			$args[] = max( 0, $offset );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		$positions = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$id      = (int) ( $row['id'] ?? 0 );
			$updated = (string) ( $row['updated_at'] ?? '' );
			if ( $id > 0 && ShipmentChangeCursor::is_utc_datetime( $updated ) ) {
				$positions[] = [ 'id' => $id, 'updated_at' => $updated ];
			}
		}

		return $positions;
	}

	private static function assert_since( string $since ): void {
		if ( ! ShipmentChangeCursor::is_utc_datetime( $since ) ) {
			throw new \InvalidArgumentException( 'changed_since must be a UTC datetime.' );
		}
	}
}
