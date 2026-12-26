<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Privacy;

use CetechDeliveryEngine\Application\Api\Idempotency\WpdbIdempotencyStore;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsEraser;
use CetechDeliveryEngine\Application\Privacy\DeliveryRecordStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Infrastructure\Persistence\AbstractWpdbRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\PickupScheduleSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\ReturnSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\RiderSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\ShipmentPromiseSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\ShipmentSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;

final class WpdbDeliveryRecordStore implements DeliveryRecordStore {

	private const FINISHED_ORDERS = [ 'wc-completed', 'wc-refunded', 'wc-cancelled', 'wc-failed', 'trash' ];

	private const FINISHED_SHIPMENTS = [ ShipmentStatus::Delivered, ShipmentStatus::Collected, ShipmentStatus::Cancelled, ShipmentStatus::ReturnedToStore ];

	private const API_MEMBERS = [ 'carrier', 'tracking_number', 'tracking_url', 'estimate_text' ];

	public function erase_order( int $order_id ): void {
		global $wpdb;

		$shipments = TableNames::for( ShipmentSchema::SHIPMENTS_SUFFIX );
		$events    = TableNames::for( ShipmentSchema::EVENTS_SUFFIX );

		// `updated_at` moves, so systems that read "changed since" also see that the details are gone.
		$this->write( $wpdb->prepare(
			"UPDATE `{$shipments}` SET tracking_number = NULL, tracking_url = NULL, tracking_carrier_display = NULL, public_note = NULL, private_note = NULL, eta_current = IF(eta_current IS NULL, NULL, eta_original), updated_at = UTC_TIMESTAMP() WHERE order_id = %d",
			$order_id
		) );
		// The correction mark is a code the history depends on, not a note.
		$this->write( $wpdb->prepare(
			"UPDATE `{$events}` e JOIN `{$shipments}` s ON s.id = e.shipment_id SET e.public_note = IF(e.public_note = %s, e.public_note, NULL), e.internal_note = NULL WHERE s.order_id = %d",
			ShipmentStatusService::CORRECTION_MARKER,
			$order_id
		) );
		if ( ReturnSchema::is_ready() ) {
			$returns = TableNames::for( ReturnSchema::RETURNS );
			// The revision moves too, so a page that is still open can't write an erased note back.
			$this->write( $wpdb->prepare( "UPDATE `{$returns}` SET customer_note = NULL, staff_note = NULL, revision = revision + 1, updated_at = UTC_TIMESTAMP() WHERE order_id = %d", $order_id ) );
		}
		$this->erase_api_answers( $order_id );
	}

	public function remove_deleted_order( int $order_id ): bool {
		global $wpdb;

		// Tidying up old copies in the other order storage deletes posts of orders that still exist.
		if ( $order_id < 1 || $this->order_exists( $order_id ) ) {
			return false;
		}

		return AbstractWpdbRepository::run_shared_unit( function () use ( $wpdb, $order_id ): bool {
			$shipments    = TableNames::for( ShipmentSchema::SHIPMENTS_SUFFIX );
			$of_shipments = "FROM `%s` t JOIN `{$shipments}` s ON s.id = t.shipment_id WHERE s.order_id = %%d";
			if ( self::has_tables_of( RiderSchema::VERSION ) ) {
				$riders = sprintf( $of_shipments, TableNames::for( RiderSchema::DELIVERIES ) );
				$cash   = $wpdb->get_col( $wpdb->prepare( "SELECT t.id {$riders} AND t.cash_collected > 0 AND t.handed_in_at IS NULL FOR UPDATE", $order_id ) );
				$this->assert_no_error();
				if ( [] !== $cash ) {
					$this->erase_order( $order_id );

					return false;
				}
				$this->write( $wpdb->prepare( "DELETE t {$riders}", $order_id ) );
			}
			if ( ReturnSchema::is_ready() ) {
				$returns = TableNames::for( ReturnSchema::RETURNS );
				$items   = TableNames::for( ReturnSchema::ITEMS );
				$this->write( $wpdb->prepare( "DELETE i FROM `{$items}` i JOIN `{$returns}` r ON r.id = i.return_id WHERE r.order_id = %d", $order_id ) );
				$this->write( $wpdb->prepare( "DELETE FROM `{$returns}` WHERE order_id = %d", $order_id ) );
			}
			if ( self::has_tables_of( PickupScheduleSchema::VERSION ) ) {
				$this->write( $wpdb->prepare( 'DELETE FROM `' . TableNames::for( PickupScheduleSchema::RESERVATIONS ) . '` WHERE order_id = %d', $order_id ) );
			}
			$this->write( $wpdb->prepare( 'DELETE t ' . sprintf( $of_shipments, TableNames::for( ShipmentSchema::ITEMS_SUFFIX ) ), $order_id ) );
			$this->write( $wpdb->prepare( 'DELETE t ' . sprintf( $of_shipments, TableNames::for( ShipmentSchema::EVENTS_SUFFIX ) ), $order_id ) );
			$this->write( $wpdb->prepare( 'DELETE FROM `' . TableNames::for( ShipmentPromiseSchema::SUFFIX ) . '` WHERE order_id = %d', $order_id ) );
			if ( $this->write( $wpdb->prepare( "DELETE FROM `{$shipments}` WHERE order_id = %d", $order_id ) ) > 0 ) {
				$this->erase_api_answers( $order_id );
			}

			return true;
		} );
	}

	public function finished_orders( string $before, int $after_id, int $limit ): array {
		global $wpdb;

		$shipments = TableNames::for( ShipmentSchema::SHIPMENTS_SUFFIX );
		$orders    = $this->uses_order_tables()
			? [ 'table' => $wpdb->prefix . 'wc_orders', 'id' => 'id', 'type' => 'type', 'status' => 'status', 'changed' => 'date_updated_gmt', 'meta' => $wpdb->prefix . 'wc_orders_meta', 'owner' => 'order_id' ]
			: [ 'table' => $wpdb->posts, 'id' => 'ID', 'type' => 'post_type', 'status' => 'post_status', 'changed' => 'post_modified_gmt', 'meta' => $wpdb->postmeta, 'owner' => 'post_id' ];
		$order     = "o.`{$orders['id']}`";
		$meta      = "SELECT 1 FROM `{$orders['meta']}` m WHERE m.`{$orders['owner']}` = {$order} AND m.meta_key = %s";
		$shipment  = "SELECT 1 FROM `{$shipments}` s WHERE s.order_id = {$order}";
		$finished  = array_map( static fn ( ShipmentStatus $status ): string => $status->value, self::FINISHED_SHIPMENTS );

		// Goods still coming back are delivery work, and a return changed lately restarts the time.
		$open_return = '';
		$return_args = [];
		if ( ReturnSchema::is_ready() ) {
			$open        = array_map( static fn ( ReturnStatus $status ): string => $status->value, ReturnStatus::open() );
			$returns     = TableNames::for( ReturnSchema::RETURNS );
			$open_return = " AND NOT EXISTS ( SELECT 1 FROM `{$returns}` r WHERE r.order_id = {$order} AND ( r.updated_at >= %s OR r.status IN (" . self::marks( $open ) . ') ) )';
			$return_args = [ $before, ...$open ];
		}

		// An order may stay in Processing after everything in it was delivered, so shipments count too.
		$sql = "SELECT {$order} AS id FROM `{$orders['table']}` o WHERE o.`{$orders['type']}` = 'shop_order' AND {$order} > %d AND o.`{$orders['changed']}` < %s"
			. " AND NOT EXISTS ( {$meta} )"
			. ' AND ( ( o.`' . $orders['status'] . '` IN (' . self::marks( self::FINISHED_ORDERS ) . ") AND EXISTS ( {$meta} ) ) OR EXISTS ( {$shipment} ) )"
			. " AND NOT EXISTS ( {$shipment} AND ( s.updated_at >= %s OR s.status NOT IN (" . self::marks( $finished ) . ') ) )'
			. $open_return
			. " ORDER BY {$order} LIMIT %d";

		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $after_id, $before, DeliveryDetailsEraser::ERASED_META, ...[ ...self::FINISHED_ORDERS, OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION, $before, ...$finished, ...$return_args, $limit ] ) );
		$this->assert_no_error();

		return array_map( intval( ... ), $ids );
	}

	/** Stored answers to repeated API requests live for a week and hold tracking details. The rest of each answer stays. */
	private function erase_api_answers( int $order_id ): void {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_id, option_value FROM `{$wpdb->options}` WHERE option_name LIKE %s AND option_value LIKE %s",
			$wpdb->esc_like( WpdbIdempotencyStore::PREFIX ) . '%',
			'%' . $wpdb->esc_like( '"order_id":' . $order_id ) . '%'
		), ARRAY_A );
		$this->assert_no_error();
		foreach ( $rows as $row ) {
			// "<12 digits>|<json>", see IdempotentWrites::encode().
			$stored = (string) $row['option_value'];
			$record = json_decode( substr( $stored, 13 ), true );
			if ( ! is_array( $record ) || ! is_array( $record['body'] ?? null ) ) {
				continue;
			}
			$record['body'] = self::without_tracking( $record['body'], $order_id, false );
			$clean          = substr( $stored, 0, 13 ) . json_encode( $record, JSON_THROW_ON_ERROR );
			if ( $clean !== $stored ) {
				$this->write( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_id = %d AND option_value = %s", $clean, (int) $row['option_id'], $stored ) );
			}
		}
	}

	/**
	 * @param array<int|string, mixed> $part
	 * @return array<int|string, mixed>
	 */
	private static function without_tracking( array $part, int $order_id, bool $inside ): array {
		$inside = $inside || $order_id === ( $part['order_id'] ?? null );
		foreach ( $part as $name => $value ) {
			if ( is_array( $value ) ) {
				$part[ $name ] = self::without_tracking( $value, $order_id, $inside );
			} elseif ( $inside && in_array( $name, self::API_MEMBERS, true ) ) {
				$part[ $name ] = null;
			}
		}

		return $part;
	}

	/** @param list<string> $values */
	private static function marks( array $values ): string {
		return implode( ', ', array_fill( 0, count( $values ), '%s' ) );
	}

	private function uses_order_tables(): bool {
		return class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	private static function has_tables_of( string $version ): bool {
		return version_compare( (string) get_option( SchemaVersion::OPTION_NAME, '0' ), $version, '>=' );
	}

	/** Asks the table itself, because WooCommerce's caches may still know a deleted order. */
	private function order_exists( int $order_id ): bool {
		global $wpdb;

		$sql    = $this->uses_order_tables() ? "SELECT id FROM `{$wpdb->prefix}wc_orders` WHERE id = %d" : "SELECT ID FROM `{$wpdb->posts}` WHERE ID = %d";
		$exists = null !== $wpdb->get_var( $wpdb->prepare( $sql, $order_id ) );
		$this->assert_no_error();

		return $exists;
	}

	/** @return int Rows changed. */
	private function write( string $sql ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared by the callers.
		$changed = $wpdb->query( $sql );
		if ( false === $changed ) {
			throw new \RuntimeException( 'Delivery details could not be removed.' );
		}

		return (int) $changed;
	}

	private function assert_no_error(): void {
		global $wpdb;

		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Delivery details could not be read.' );
		}
	}
}
