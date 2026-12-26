<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\DeliveryWorkReaderInterface;

/**
 * Two bounded queries for a page of work: one count per list, one page of ids.
 */
final class WpdbDeliveryWorkReader implements DeliveryWorkReaderInterface {

	public function counts(): array {
		global $wpdb;

		$table  = TableNames::for( ShipmentSchema::SHIPMENTS_SUFFIX );
		$counts = array_fill_keys( DeliveryJourney::OPEN_STAGES, 0 );
		$open   = array_merge( ...array_map( DeliveryJourney::statuses_in( ... ), DeliveryJourney::OPEN_STAGES ) );
		$codes  = array_values( array_unique( array_map( static fn ( ShipmentStatus $status ): string => $status->value, $open ) ) );
		$in     = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT `status`, COUNT(*) AS `total` FROM `{$table}` WHERE `status` IN ({$in}) GROUP BY `status`", ...$codes ), ARRAY_A );

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$status = ShipmentStatus::tryFromMachineCode( (string) $row['status'] );

			foreach ( DeliveryJourney::OPEN_STAGES as $stage ) {
				if ( null !== $status && in_array( $status, DeliveryJourney::statuses_in( $stage ), true ) ) {
					$counts[ $stage ] += (int) $row['total'];
					break;
				}
			}
		}

		if ( $counts[ DeliveryJourney::STAGE_PACK ] > 0 ) {
			[ $where, $args ] = $this->condition( DeliveryJourney::STAGE_SEND );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$packed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` s WHERE {$where}", ...$args ) );

			$counts[ DeliveryJourney::STAGE_SEND ]  = $packed;
			$counts[ DeliveryJourney::STAGE_PACK ] -= $packed;
		}

		return $counts;
	}

	public function ids( array $stages, int $limit, int $offset = 0 ): array {
		$stages = array_values( array_intersect( DeliveryJourney::OPEN_STAGES, $stages ) );

		if ( [] === $stages || $limit < 1 ) {
			return [];
		}

		global $wpdb;

		$table = TableNames::for( ShipmentSchema::SHIPMENTS_SUFFIX );
		$where = [];
		$args  = [];

		foreach ( $stages as $stage ) {
			[ $part, $values ] = $this->condition( $stage );
			$where[]           = "( {$part} )";
			$args              = array_merge( $args, $values );
		}

		$problems = array_map( static fn ( ShipmentStatus $status ): string => $status->value, DeliveryJourney::statuses_in( DeliveryJourney::STAGE_PROBLEM ) );
		$first    = implode( ', ', array_fill( 0, count( $problems ), '%s' ) );
		$sql      = "SELECT s.`id` FROM `{$table}` s WHERE " . implode( ' OR ', $where ) . " ORDER BY ( s.`status` IN ({$first}) ) DESC, s.`id` ASC LIMIT %d OFFSET %d";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, ...array_merge( $args, $problems, [ $limit, max( 0, $offset ) ] ) ) ) );
	}

	public function packed( array $shipment_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $shipment_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( [] === $ids ) {
			return [];
		}

		global $wpdb;

		$table            = TableNames::for( ShipmentSchema::SHIPMENTS_SUFFIX );
		$in               = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		[ $where, $args ] = $this->condition( DeliveryJourney::STAGE_SEND );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT s.`id` FROM `{$table}` s WHERE s.`id` IN ({$in}) AND {$where}", ...$ids, ...$args ) ) );
	}

	/**
	 * @return array{0: string, 1: list<string>}
	 */
	private function condition( string $stage ): array {
		if ( DeliveryJourney::STAGE_PACK !== $stage && DeliveryJourney::STAGE_SEND !== $stage ) {
			$codes = array_map( static fn ( ShipmentStatus $status ): string => $status->value, DeliveryJourney::statuses_in( $stage ) );

			return [ 's.`status` IN (' . implode( ', ', array_fill( 0, count( $codes ), '%s' ) ) . ')', $codes ];
		}

		// The same rule as DeliveryJourney::is_packed(): the newest packing note, unless the status changed after it.
		$events = TableNames::for( ShipmentSchema::EVENTS_SUFFIX );
		$newest = "SELECT CONCAT( e.`event_type`, ':', COALESCE( e.`internal_note`, '' ) ) FROM `{$events}` e WHERE e.`shipment_id` = s.`id` AND ( e.`event_type` = %s OR ( e.`event_type` = %s AND e.`internal_note` IN ( %s, %s ) ) ) ORDER BY e.`event_at` DESC, e.`id` DESC LIMIT 1";
		$packed = "( s.`fulfilment_choice` <> %s AND COALESCE( ( {$newest} ), '' ) = %s )";

		return [
			's.`status` = %s AND ' . ( DeliveryJourney::STAGE_SEND === $stage ? '' : 'NOT ' ) . $packed,
			[
				ShipmentStatus::Processing->value,
				FulfilmentChoice::StorePickup->value,
				ShipmentEventType::StatusChanged->value,
				ShipmentEventType::NoteAdded->value,
				DeliveryJourney::NOTE_PACKED,
				DeliveryJourney::NOTE_NOT_PACKED,
				ShipmentEventType::NoteAdded->value . ':' . DeliveryJourney::NOTE_PACKED,
			],
		];
	}
}
