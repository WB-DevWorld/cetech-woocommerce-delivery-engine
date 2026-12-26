<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentAggregateWriteResult;
use CetechDeliveryEngine\Domain\Shipment\ShipmentConcurrentEditException;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEventCode;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Domain\Shipment\ShipmentListResult;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

/**
 * Canonical V1 shipment store. Does not dual-write to WooCommerce Fulfillments.
 *
 * COR-031: aggregate repair runs under a row lock on the parent (SELECT ... FOR UPDATE), so
 * independent writers serialise and the Created event is appended once; completeness compares
 * the frozen required item set exactly. COR-032: operational edits write only their own columns
 * together with their event, guarded by the values the editor loaded.
 */
final class WpdbShipmentRepository extends AbstractWpdbRepository implements ShipmentRepositoryInterface {

	protected function table_suffix(): string {
		return ShipmentSchema::SHIPMENTS_SUFFIX;
	}

	public function create( Shipment $shipment ): Shipment {
		$existing = $this->findByOrderAndGroup( $shipment->order_id, $shipment->delivery_group_id );

		if ( null !== $existing ) {
			return $existing;
		}

		$now = $this->database_now();
		$row = $this->to_shipment_row( $shipment, $now, true );

		$id = $this->insert_row( $row['data'], $row['formats'] );

		if ( $id <= 0 ) {
			if ( $this->is_duplicate_key_error() ) {
				$existing = $this->findByOrderAndGroup( $shipment->order_id, $shipment->delivery_group_id );

				if ( null !== $existing ) {
					return $existing;
				}
			}

			throw new \RuntimeException( 'Failed to create shipment record.' );
		}

		$created = $this->findById( $id );

		if ( null === $created ) {
			throw new \RuntimeException( 'Shipment insert succeeded but the row could not be reloaded.' );
		}

		return $created;
	}

	public function findById( int $id ): ?Shipment {
		if ( $id <= 0 ) {
			return null;
		}

		$row = $this->fetch_row_by_id( $id );

		return is_array( $row ) ? $this->hydrate_shipment( $row ) : null;
	}

	public function findByOrderAndGroup( int $order_id, string $delivery_group_id ): ?Shipment {
		if ( $order_id <= 0 || '' === $delivery_group_id ) {
			return null;
		}

		global $wpdb;

		$table = $this->table_name();
		$sql   = "SELECT * FROM `{$table}` WHERE `order_id` = %d AND `delivery_group_id` = %s LIMIT 1";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $order_id, $delivery_group_id ), ARRAY_A );

		return is_array( $row ) ? $this->hydrate_shipment( $row ) : null;
	}

	public function findByIdempotencyKey( string $idempotency_key ): ?Shipment {
		if ( '' === $idempotency_key ) {
			return null;
		}

		global $wpdb;

		$table = $this->table_name();
		$sql   = "SELECT * FROM `{$table}` WHERE `idempotency_key` = %s LIMIT 1";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $idempotency_key ), ARRAY_A );

		return is_array( $row ) ? $this->hydrate_shipment( $row ) : null;
	}

	public const PAGE_SIZE = 100;

	/**
	 * Every shipment of the order, read in bounded pages (COR-033): an order with more
	 * than one page of delivery groups no longer loses its later groups.
	 */
	public function findByOrderId( int $order_id ): array {
		if ( $order_id <= 0 ) {
			return [];
		}

		$items = [];
		$page  = 1;

		do {
			$result = $this->list( [ 'order_id' => $order_id ], $page, self::PAGE_SIZE );

			foreach ( $result->items as $shipment ) {
				$items[ $shipment->id ] = $shipment;
			}

			++$page;
		} while ( count( $result->items ) >= self::PAGE_SIZE && count( $items ) < $result->total );

		return array_values( $items );
	}

	public function findByIds( array $ids ): array {
		$wanted = [];

		foreach ( $ids as $id ) {
			$id = (int) $id;

			if ( $id > 0 ) {
				$wanted[ $id ] = $id;
			}
		}

		if ( [] === $wanted ) {
			return [];
		}

		global $wpdb;

		$table = $this->table_name();
		$found = [];

		foreach ( array_chunk( array_values( $wanted ), self::PAGE_SIZE ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "SELECT * FROM `{$table}` WHERE `id` IN ({$placeholders})";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$chunk ), ARRAY_A );

			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				if ( is_array( $row ) ) {
					$shipment = $this->hydrate_shipment( $row );
					$found[ $shipment->id ] = $shipment;
				}
			}
		}

		return $found;
	}

	public function list( array $criteria = [], int $page = 1, int $per_page = 20 ): ShipmentListResult {
		global $wpdb;

		$page     = max( 1, $page );
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = ( $page - 1 ) * $per_page;

		$table = $this->table_name();
		$where = '1=1';
		$args  = [];

		if ( isset( $criteria['status'] ) && '' !== (string) $criteria['status'] ) {
			$status = ShipmentStatus::tryFromMachineCode( (string) $criteria['status'] );

			if ( null === $status ) {
				return new ShipmentListResult( [], 0, $page, $per_page );
			}

			$where .= ' AND `status` = %s';
			$args[] = $status->value;

			if ( isset( $criteria['in_status_since_before'] ) ) {
				$events = TableNames::for( ShipmentSchema::EVENTS_SUFFIX );
				$where .= " AND NOT EXISTS ( SELECT 1 FROM `{$events}` WHERE `{$events}`.`shipment_id` = `{$table}`.`id` AND `{$events}`.`to_status` = %s AND `{$events}`.`event_at` >= %s )";
				$args[] = $status->value;
				$args[] = (string) $criteria['in_status_since_before'];
			}
		}

		if ( isset( $criteria['order_id'] ) ) {
			$order_id = (int) $criteria['order_id'];

			if ( $order_id <= 0 ) {
				return new ShipmentListResult( [], 0, $page, $per_page );
			}

			$where .= ' AND `order_id` = %d';
			$args[] = $order_id;
		}

		$search = isset( $criteria['search'] ) ? trim( (string) $criteria['search'] ) : '';

		if ( '' !== $search ) {
			$like = $this->like_prefix( $search );
			$where .= ' AND ( `shipment_number` LIKE %s OR `tracking_number` LIKE %s';
			$args[] = $like;
			$args[] = $like;

			if ( ctype_digit( $search ) ) {
				$where .= ' OR `id` = %d OR `order_id` = %d';
				$args[] = (int) $search;
				$args[] = (int) $search;
			}

			// Orders found by something that only the order knows, such as the customer's name.
			$orders = array_values( array_unique( array_map( 'intval', (array) ( $criteria['search_order_ids'] ?? [] ) ) ) );

			if ( [] !== $orders ) {
				$where .= ' OR `order_id` IN (' . implode( ', ', array_fill( 0, count( $orders ), '%d' ) ) . ')';
				$args   = array_merge( $args, $orders );
			}

			$where .= ' )';
		}

		$count_sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where}";
		$list_sql  = "SELECT * FROM `{$table}` WHERE {$where} ORDER BY `updated_at` DESC, `id` DESC LIMIT %d OFFSET %d";

		if ( [] === $args ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total = (int) $wpdb->get_var( $count_sql );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $list_sql, $per_page, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, ...$args ) );
			$list_args = array_merge( $args, [ $per_page, $offset ] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $list_sql, ...$list_args ), ARRAY_A );
		}

		$items = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) ) {
				$items[] = $this->hydrate_shipment( $row );
			}
		}

		return new ShipmentListResult( $items, $total, $page, $per_page );
	}

	public function findDeliveries( array $statuses, int $limit, string $delivered_from = '' ): array {
		if ( [] === $statuses || $limit < 1 ) {
			return [];
		}

		global $wpdb;

		$table = $this->table_name();
		$args  = array_map( static fn ( ShipmentStatus $status ): string => $status->value, array_values( $statuses ) );
		$where = '`status` IN (' . implode( ', ', array_fill( 0, count( $args ), '%s' ) ) . ') AND `fulfilment_choice` <> %s';
		$args[] = FulfilmentChoice::StorePickup->value;

		if ( '' !== $delivered_from ) {
			$where .= ' AND `delivered_at` >= %s';
			$args[] = $delivered_from;
		}

		$args[] = $limit;
		$sql    = "SELECT * FROM `{$table}` WHERE {$where} ORDER BY `id` DESC LIMIT %d";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		return array_map( $this->hydrate_shipment( ... ), array_values( array_filter( is_array( $rows ) ? $rows : [], 'is_array' ) ) );
	}

	public function update( Shipment $shipment ): Shipment {
		if ( $shipment->id <= 0 ) {
			throw new \InvalidArgumentException( 'Cannot update a shipment that has not been persisted.' );
		}

		$now = $this->database_now();
		$row = $this->to_shipment_row( $shipment, $now, false );

		if ( ! $this->update_row( $shipment->id, $row['data'], $row['formats'] ) ) {
			throw new \RuntimeException( sprintf( 'Failed to update shipment %d.', $shipment->id ) );
		}

		$updated = $this->findById( $shipment->id );

		if ( null === $updated ) {
			throw new \RuntimeException( sprintf( 'Shipment %d could not be reloaded after update.', $shipment->id ) );
		}

		return $updated;
	}

	public function replaceItems( int $shipment_id, array $items ): void {
		if ( $shipment_id <= 0 ) {
			throw new \InvalidArgumentException( 'replaceItems requires a persisted shipment_id.' );
		}

		if ( null === $this->findById( $shipment_id ) ) {
			throw new \RuntimeException( sprintf( 'Cannot replace items for missing shipment %d.', $shipment_id ) );
		}

		global $wpdb;

		$table = TableNames::for( ShipmentSchema::ITEMS_SUFFIX );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, [ 'shipment_id' => $shipment_id ], [ '%d' ] );

		foreach ( $items as $item ) {
			if ( ! $item instanceof ShipmentItem ) {
				throw new \InvalidArgumentException( 'replaceItems expects ShipmentItem instances.' );
			}

			$now = $this->database_now();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$inserted = $wpdb->insert(
				$table,
				[
					'shipment_id'           => $shipment_id,
					'order_id'              => $item->order_id,
					'order_item_id'         => $item->order_item_id,
					'product_id'            => $item->product_id,
					'variation_id'          => $item->variation_id,
					'quantity'              => $item->quantity,
					'product_name_snapshot' => $item->product_name_snapshot,
					'created_at'            => '' !== $item->created_at ? $item->created_at : $now,
				],
				[ '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s' ]
			);

			if ( false === $inserted ) {
				throw new \RuntimeException( 'Failed to persist shipment item.' );
			}
		}

		$this->touch( $shipment_id );
	}

	public function findItems( int $shipment_id ): array {
		if ( $shipment_id <= 0 ) {
			return [];
		}

		global $wpdb;

		$table = TableNames::for( ShipmentSchema::ITEMS_SUFFIX );
		$sql   = "SELECT * FROM `{$table}` WHERE `shipment_id` = %d ORDER BY `id` ASC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $shipment_id ), ARRAY_A );

		$items = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) ) {
				$items[] = $this->hydrate_item( $row );
			}
		}

		return $items;
	}

	public function findItemsByShipmentIds( array $shipment_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $shipment_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		global $wpdb;

		$table = TableNames::for( ShipmentSchema::ITEMS_SUFFIX );
		$items = [];

		foreach ( array_chunk( $ids, self::PAGE_SIZE ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "SELECT * FROM `{$table}` WHERE `shipment_id` IN ({$placeholders}) ORDER BY `id` ASC";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$chunk ), ARRAY_A );

			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				if ( is_array( $row ) ) {
					$items[ (int) $row['shipment_id'] ][] = $this->hydrate_item( $row );
				}
			}
		}

		return $items;
	}

	public function countItemsByShipmentIds( array $shipment_ids ): array {
		$ids = [];

		foreach ( $shipment_ids as $id ) {
			$id = (int) $id;

			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		if ( [] === $ids ) {
			return [];
		}

		global $wpdb;

		$ids           = array_values( $ids );
		$placeholders  = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$table         = TableNames::for( ShipmentSchema::ITEMS_SUFFIX );
		$sql           = "SELECT `shipment_id`, COUNT(*) AS `item_count` FROM `{$table}` WHERE `shipment_id` IN ({$placeholders}) GROUP BY `shipment_id`";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$ids ), ARRAY_A );

		$counts = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$shipment_id = (int) ( $row['shipment_id'] ?? 0 );

			if ( $shipment_id > 0 ) {
				$counts[ $shipment_id ] = (int) ( $row['item_count'] ?? 0 );
			}
		}

		return $counts;
	}

	public function appendEvent( ShipmentEvent $event ): ShipmentEvent {
		if ( $event->shipment_id <= 0 ) {
			throw new \InvalidArgumentException( 'Cannot append an event without a shipment_id.' );
		}

		global $wpdb;

		$now   = $this->database_now();
		$table = TableNames::for( ShipmentSchema::EVENTS_SUFFIX );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$table,
			[
				'shipment_id'   => $event->shipment_id,
				'event_type'    => $event->event_type->value,
				'from_status'   => $event->from_status?->value,
				'to_status'     => $event->to_status?->value,
				'public_note'   => $event->public_note,
				'internal_note' => $event->internal_note,
				'actor_user_id' => $event->actor_user_id,
				'source'        => $event->source->value,
				'event_at'      => $event->event_at,
				'created_at'    => '' !== $event->created_at ? $event->created_at : $now,
			],
			[ '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' ]
		);

		if ( false === $inserted ) {
			throw new \RuntimeException( 'Failed to append shipment event.' );
		}

		$id = (int) $wpdb->insert_id;
		$this->touch( $event->shipment_id );
		$stored = $this->find_event_by_id( $id );

		if ( null === $stored ) {
			throw new \RuntimeException( 'Shipment event insert succeeded but the row could not be reloaded.' );
		}

		return $stored;
	}

	/**
	 * The database server's UTC time. Promise revisions stamp `updated_at` from that clock, so these
	 * writes use it too: with two clocks a later write could carry an earlier time and be missed by
	 * "changed since" readers. PHP's clock is used only when the server gives no usable answer.
	 */
	private function database_now(): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$now = $wpdb->get_var( 'SELECT UTC_TIMESTAMP()' );

		return is_string( $now ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $now )
			? $now
			: gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Marks the parent shipment as changed now, so "changed since" readers see item and event
	 * writes as well as field writes. Runs inside the caller's transaction when there is one.
	 */
	private function touch( int $shipment_id ): void {
		if ( $shipment_id <= 0 ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$touched = $wpdb->update( $this->table_name(), [ 'updated_at' => $this->database_now() ], [ 'id' => $shipment_id ], [ '%s' ], [ '%d' ] );

		if ( false === $touched ) {
			throw new \RuntimeException( sprintf( 'Failed to mark shipment %d as changed.', $shipment_id ) );
		}
	}

	public function findEvents( int $shipment_id ): array {
		if ( $shipment_id <= 0 ) {
			return [];
		}

		global $wpdb;

		$table = TableNames::for( ShipmentSchema::EVENTS_SUFFIX );
		$sql   = "SELECT * FROM `{$table}` WHERE `shipment_id` = %d ORDER BY `event_at` ASC, `id` ASC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $shipment_id ), ARRAY_A );

		$events = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) ) {
				$events[] = $this->hydrate_event( $row );
			}
		}

		return $events;
	}

	public function maxEventId(): int {
		global $wpdb;

		$table = TableNames::for( ShipmentSchema::EVENTS_SUFFIX );
		$sql   = "SELECT COALESCE(MAX(`id`), 0) FROM `{$table}`";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $sql );
	}

	public function countDistinctShipmentsWithEventsAfter( int $after_event_id ): int {
		global $wpdb;

		$table = TableNames::for( ShipmentSchema::EVENTS_SUFFIX );
		$sql   = "SELECT COUNT(DISTINCT `shipment_id`) FROM `{$table}` WHERE `id` > %d";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, max( 0, $after_event_id ) ) );
	}

	public function ensureCompleteAggregate(
		Shipment $draft,
		array $items,
		ShipmentEventSource $created_source = ShipmentEventSource::System,
		?int $created_actor_user_id = null
	): ShipmentAggregateWriteResult {
		return $this->transact(
			function () use ( $draft, $items, $created_source, $created_actor_user_id ): ShipmentAggregateWriteResult {
				// COR-031: lock the parent row so concurrent repairs of one aggregate serialise.
				$existing = $this->find_for_update( $draft->order_id, $draft->delivery_group_id );
				$status   = ShipmentAggregateWriteResult::CREATED;

				if ( null === $existing ) {
					$existing = $this->insert_new_shipment( $draft );
					$locked   = $this->find_for_update( $draft->order_id, $draft->delivery_group_id );
					$existing = $locked ?? $existing;
				} else {
					$status = ShipmentAggregateWriteResult::ALREADY_COMPLETE;
				}

				$changed = $this->ensure_items( $existing->id, $items );

				if ( $this->ensure_created_event( $existing->id, $created_source, $created_actor_user_id ) ) {
					$changed = true;
				}

				if ( ! $this->aggregateIsComplete( $existing->id, $items ) ) {
					throw new \RuntimeException( 'Shipment aggregate is incomplete after write.' );
				}

				if ( ShipmentAggregateWriteResult::CREATED !== $status && $changed ) {
					$status = ShipmentAggregateWriteResult::REPAIRED;
					$this->touch( $existing->id );
				}

				$reloaded = $this->findById( $existing->id );

				if ( null === $reloaded ) {
					throw new \RuntimeException( 'Shipment aggregate could not be reloaded.' );
				}

				return new ShipmentAggregateWriteResult( $reloaded, $status );
			}
		);
	}

	/**
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	private function transact( callable $work ): mixed {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		AbstractWpdbRepository::begin_shared_transaction();

		try {
			$result = $work();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			AbstractWpdbRepository::commit_shared_transaction();

			return $result;
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			AbstractWpdbRepository::rollback_shared_transaction();

			throw $exception;
		}
	}

	/**
	 * Parent row read with an exclusive row lock inside the open transaction.
	 */
	private function find_for_update( int $order_id, string $delivery_group_id ): ?Shipment {
		if ( $order_id <= 0 || '' === $delivery_group_id ) {
			return null;
		}

		global $wpdb;

		$table = $this->table_name();
		$sql   = "SELECT * FROM `{$table}` WHERE `order_id` = %d AND `delivery_group_id` = %s LIMIT 1 FOR UPDATE";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $order_id, $delivery_group_id ), ARRAY_A );

		return is_array( $row ) ? $this->hydrate_shipment( $row ) : null;
	}

	public function updateFieldsWithEvent( int $shipment_id, array $fields, array $expected, ShipmentEvent ...$events ): Shipment {
		if ( $shipment_id <= 0 ) {
			throw new \InvalidArgumentException( 'updateFieldsWithEvent requires a persisted shipment_id.' );
		}

		if ( [] === $fields ) {
			throw new \InvalidArgumentException( 'updateFieldsWithEvent requires at least one column.' );
		}

		return $this->transact(
			function () use ( $shipment_id, $fields, $expected, $events ): Shipment {
				global $wpdb;

				$table = $this->table_name();
				$data  = $fields;
				$data['updated_at'] = $this->database_now();
				$where = array_merge( [ 'id' => $shipment_id ], $expected );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$updated = $wpdb->update( $table, $data, $where );

				if ( false === $updated ) {
					throw new \RuntimeException( sprintf( 'Failed to update shipment %d.', $shipment_id ) );
				}

				if ( 0 === (int) $updated ) {
					$row = $this->fetch_row_by_id( $shipment_id );

					if ( ! is_array( $row ) ) {
						throw new \RuntimeException( sprintf( 'Shipment %d could not be found.', $shipment_id ) );
					}

					// A partial earlier write or an identical retry already holds the target values:
					// treat the row as applied and only complete the attributable event(s).
					foreach ( $fields as $column => $value ) {
						if ( $this->column_value( $row[ $column ] ?? null ) !== $this->column_value( $value ) ) {
							throw new ShipmentConcurrentEditException( $shipment_id );
						}
					}
				}

				foreach ( $events as $event ) {
					$this->appendEvent(
						$event->shipment_id === $shipment_id ? $event : $this->event_for_shipment( $event, $shipment_id )
					);
				}

				$reloaded = $this->findById( $shipment_id );

				if ( null === $reloaded ) {
					throw new \RuntimeException( sprintf( 'Shipment %d could not be reloaded after update.', $shipment_id ) );
				}

				return $reloaded;
			}
		);
	}

	private function event_for_shipment( ShipmentEvent $event, int $shipment_id ): ShipmentEvent {
		return new ShipmentEvent(
			$event->id,
			$shipment_id,
			$event->event_type,
			$event->from_status,
			$event->to_status,
			$event->public_note,
			$event->internal_note,
			$event->actor_user_id,
			$event->source,
			$event->event_at,
			$event->created_at
		);
	}

	private function column_value( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}

		if ( $value instanceof \BackedEnum ) {
			$value = $value->value;
		}

		$string = trim( (string) $value );

		return '' === $string ? null : $string;
	}

	private function insert_new_shipment( Shipment $shipment ): Shipment {
		$now = $this->database_now();
		$row = $this->to_shipment_row( $shipment, $now, true );
		$id  = $this->insert_row( $row['data'], $row['formats'] );

		if ( $id <= 0 ) {
			if ( $this->is_duplicate_key_error() ) {
				$existing = $this->findByOrderAndGroup( $shipment->order_id, $shipment->delivery_group_id );

				if ( null !== $existing ) {
					return $existing;
				}
			}

			throw new \RuntimeException( 'Failed to create shipment record.' );
		}

		$created = $this->findById( $id );

		if ( null === $created ) {
			throw new \RuntimeException( 'Shipment insert succeeded but the row could not be reloaded.' );
		}

		return $created;
	}

	/**
	 * Repair the stored items to the frozen required set (COR-031): missing rows are inserted,
	 * rows with a different order, quantity or product are corrected, rows outside the set are removed.
	 *
	 * @param list<ShipmentItem> $items
	 */
	private function ensure_items( int $shipment_id, array $items ): bool {
		$existing  = $this->findItems( $shipment_id );
		$stored    = [];
		$expected  = [];
		$changed   = false;

		foreach ( $existing as $item ) {
			$stored[ $item->order_item_id ] = $item;
		}

		foreach ( $items as $item ) {
			$expected[ $item->order_item_id ] = true;
			$current = $stored[ $item->order_item_id ] ?? null;

			if ( null === $current ) {
				$this->insert_item( $shipment_id, $item );
				$changed = true;
				continue;
			}

			if ( ! self::item_matches( $current, $item ) ) {
				$this->correct_item( $current->id, $item );
				$changed = true;
			}
		}

		foreach ( $stored as $order_item_id => $current ) {
			if ( isset( $expected[ $order_item_id ] ) ) {
				continue;
			}

			$this->delete_item( $current->id );
			$changed = true;
		}

		return $changed;
	}

	private static function item_matches( ShipmentItem $stored, ShipmentItem $expected ): bool {
		return $stored->order_item_id === $expected->order_item_id
			&& $stored->order_id === $expected->order_id
			&& $stored->quantity === $expected->quantity
			&& ( $stored->product_id ?? 0 ) === ( $expected->product_id ?? 0 )
			&& ( $stored->variation_id ?? 0 ) === ( $expected->variation_id ?? 0 );
	}

	private function correct_item( int $item_id, ShipmentItem $item ): void {
		global $wpdb;

		$table = TableNames::for( ShipmentSchema::ITEMS_SUFFIX );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			[
				'order_id'              => $item->order_id,
				'product_id'            => $item->product_id,
				'variation_id'          => $item->variation_id,
				'quantity'              => $item->quantity,
				'product_name_snapshot' => $item->product_name_snapshot,
			],
			[ 'id' => $item_id ],
			[ '%d', '%d', '%d', '%d', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			throw new \RuntimeException( 'Failed to correct shipment item.' );
		}
	}

	private function delete_item( int $item_id ): void {
		global $wpdb;

		$table = TableNames::for( ShipmentSchema::ITEMS_SUFFIX );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete( $table, [ 'id' => $item_id ], [ '%d' ] );

		if ( false === $deleted ) {
			throw new \RuntimeException( 'Failed to remove a shipment item outside the required set.' );
		}
	}

	private function insert_item( int $shipment_id, ShipmentItem $item ): void {
		global $wpdb;

		$table = TableNames::for( ShipmentSchema::ITEMS_SUFFIX );
		$now   = $this->database_now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$table,
			[
				'shipment_id'           => $shipment_id,
				'order_id'              => $item->order_id,
				'order_item_id'         => $item->order_item_id,
				'product_id'            => $item->product_id,
				'variation_id'          => $item->variation_id,
				'quantity'              => $item->quantity,
				'product_name_snapshot' => $item->product_name_snapshot,
				'created_at'            => '' !== $item->created_at ? $item->created_at : $now,
			],
			[ '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s' ]
		);

		if ( false === $inserted ) {
			if ( $this->is_duplicate_key_error() ) {
				return;
			}

			throw new \RuntimeException( 'Failed to persist shipment item.' );
		}
	}

	private function ensure_created_event(
		int $shipment_id,
		ShipmentEventSource $created_source = ShipmentEventSource::System,
		?int $created_actor_user_id = null
	): bool {
		foreach ( $this->findEvents( $shipment_id ) as $event ) {
			if ( $event->event_type->is( ShipmentEventType::Created ) ) {
				return false;
			}
		}

		$actor = ShipmentEventSource::Staff === $created_source && null !== $created_actor_user_id && $created_actor_user_id > 0
			? $created_actor_user_id
			: null;

		$this->appendEvent(
			ShipmentEvent::create(
				$shipment_id,
				ShipmentEventType::Created,
				$created_source,
				null,
				ShipmentStatus::AwaitingFulfilment,
				null,
				null,
				$actor
			)
		);

		return true;
	}

	public function aggregateIsComplete( int $shipment_id, array $expected_items ): bool {
		if ( $shipment_id <= 0 ) {
			return false;
		}

		$stored = [];

		foreach ( $this->findItems( $shipment_id ) as $item ) {
			$stored[ $item->order_item_id ] = $item;
		}

		$seen = [];

		foreach ( $expected_items as $item ) {
			if ( ! $item instanceof ShipmentItem ) {
				return false;
			}

			$current = $stored[ $item->order_item_id ] ?? null;

			if ( null === $current || ! self::item_matches( $current, $item ) ) {
				return false;
			}

			$seen[ $item->order_item_id ] = true;
		}

		if ( count( $seen ) !== count( $stored ) ) {
			return false;
		}

		foreach ( $this->findEvents( $shipment_id ) as $event ) {
			if ( $event->event_type->is( ShipmentEventType::Created ) ) {
				return true;
			}
		}

		return false;
	}

	private function find_event_by_id( int $id ): ?ShipmentEvent {
		global $wpdb;

		$table = TableNames::for( ShipmentSchema::EVENTS_SUFFIX );
		$sql   = "SELECT * FROM `{$table}` WHERE `id` = %d LIMIT 1";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $id ), ARRAY_A );

		return is_array( $row ) ? $this->hydrate_event( $row ) : null;
	}

	/**
	 * @return array{data: array<string, mixed>, formats: list<string>}
	 */
	private function to_shipment_row( Shipment $shipment, string $now, bool $for_insert ): array {
		$data = [
			'order_id'                      => $shipment->order_id,
			'shipment_number'               => $shipment->shipment_number,
			'idempotency_key'               => $shipment->idempotency_key,
			'delivery_group_id'             => $shipment->delivery_group_id,
			'status'                        => $shipment->status->value,
			'fulfilment_availability'       => $shipment->fulfilment_availability,
			'fulfilment_choice'             => $shipment->fulfilment_choice,
			'delivery_offer_id'             => $shipment->delivery_offer_id,
			'delivery_offer_public_label'   => $shipment->delivery_offer_public_label,
			'route'                         => $shipment->route,
			'service_level'                 => $shipment->service_level,
			'carrier_visibility'            => $shipment->carrier_visibility,
			'public_carrier_name'           => $shipment->public_carrier_name,
			'destination_zone_id'           => $shipment->destination_zone_id,
			'logistics_profile_id'          => $shipment->logistics_profile_id,
			'supplier_id'                   => $shipment->supplier_id,
			'origin_id'                     => $shipment->origin_id,
			'currency_code'                 => $shipment->currency_code,
			'customer_paid_shipping_amount' => $shipment->customer_paid_shipping_amount,
			'rate_card_id'                  => $shipment->rate_card_id,
			'rate_card_code'                => $shipment->rate_card_code,
			'internal_cost'                 => $shipment->internal_cost,
			'eta_original'                  => $shipment->eta_original,
			'eta_current'                   => $shipment->eta_current,
			'tracking_number'               => $shipment->tracking_number,
			'tracking_url'                  => $shipment->tracking_url,
			'tracking_carrier_display'      => $shipment->tracking_carrier_display,
			'dispatch_at'                   => $shipment->dispatch_at,
			'delivered_at'                  => $shipment->delivered_at,
			'public_note'                   => $shipment->public_note,
			'private_note'                  => $shipment->private_note,
			'wc_fulfillment_id'             => $shipment->wc_fulfillment_id,
			// Every write stamps the time of the write, never a value loaded earlier: readers that page
			// by "changed since" (the REST shipments cursor) must see each change.
			'updated_at'                    => $now,
		];

		$formats = [
			'%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s',
			'%d', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s',
			'%s', '%s', '%s', '%s', '%d', '%s',
		];

		if ( $for_insert ) {
			$data['created_at'] = '' !== $shipment->created_at ? $shipment->created_at : $now;
			$formats[]          = '%s';
		}

		return [
			'data'    => $data,
			'formats' => $formats,
		];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate_shipment( array $row ): Shipment {
		$status = ShipmentStatus::tryFromMachineCode( (string) ( $row['status'] ?? '' ) );

		if ( null === $status ) {
			throw new \RuntimeException( 'Persisted shipment status is not a recognised machine code.' );
		}

		return new Shipment(
			(int) ( $row['id'] ?? 0 ),
			(int) ( $row['order_id'] ?? 0 ),
			(string) ( $row['shipment_number'] ?? '' ),
			(string) ( $row['idempotency_key'] ?? '' ),
			(string) ( $row['delivery_group_id'] ?? '' ),
			$status,
			(string) ( $row['fulfilment_availability'] ?? '' ),
			(string) ( $row['fulfilment_choice'] ?? '' ),
			$this->nullable_int( $row['delivery_offer_id'] ?? null ),
			$this->nullable_string( $row['delivery_offer_public_label'] ?? null ),
			$this->nullable_string( $row['route'] ?? null ),
			$this->nullable_string( $row['service_level'] ?? null ),
			$this->nullable_string( $row['carrier_visibility'] ?? null ),
			$this->nullable_string( $row['public_carrier_name'] ?? null ),
			$this->nullable_int( $row['destination_zone_id'] ?? null ),
			$this->nullable_int( $row['logistics_profile_id'] ?? null ),
			$this->nullable_int( $row['supplier_id'] ?? null ),
			$this->nullable_int( $row['origin_id'] ?? null ),
			(string) ( $row['currency_code'] ?? '' ),
			$this->nullable_string( $row['customer_paid_shipping_amount'] ?? null ),
			$this->nullable_int( $row['rate_card_id'] ?? null ),
			$this->nullable_string( $row['rate_card_code'] ?? null ),
			$this->nullable_string( $row['internal_cost'] ?? null ),
			$this->nullable_string( $row['eta_original'] ?? null ),
			$this->nullable_string( $row['eta_current'] ?? null ),
			$this->nullable_string( $row['tracking_number'] ?? null ),
			$this->nullable_string( $row['tracking_url'] ?? null ),
			$this->nullable_string( $row['tracking_carrier_display'] ?? null ),
			$this->nullable_string( $row['dispatch_at'] ?? null ),
			$this->nullable_string( $row['delivered_at'] ?? null ),
			$this->nullable_string( $row['public_note'] ?? null ),
			$this->nullable_string( $row['private_note'] ?? null ),
			$this->nullable_int( $row['wc_fulfillment_id'] ?? null ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' )
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate_item( array $row ): ShipmentItem {
		return new ShipmentItem(
			(int) ( $row['id'] ?? 0 ),
			(int) ( $row['shipment_id'] ?? 0 ),
			(int) ( $row['order_id'] ?? 0 ),
			(int) ( $row['order_item_id'] ?? 0 ),
			$this->nullable_int( $row['product_id'] ?? null ),
			$this->nullable_int( $row['variation_id'] ?? null ),
			max( 1, (int) ( $row['quantity'] ?? 1 ) ),
			(string) ( $row['product_name_snapshot'] ?? '' ),
			(string) ( $row['created_at'] ?? '' )
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate_event( array $row ): ShipmentEvent {
		$event_type = ShipmentEventCode::fromPersisted( (string) ( $row['event_type'] ?? '' ) );
		$source     = ShipmentEventSource::tryFrom( (string) ( $row['source'] ?? '' ) );

		if ( null === $source ) {
			throw new \RuntimeException( 'Persisted shipment event source is not a recognised machine code.' );
		}

		$from = isset( $row['from_status'] ) && '' !== (string) $row['from_status']
			? ShipmentStatus::tryFromMachineCode( (string) $row['from_status'] )
			: null;
		$to = isset( $row['to_status'] ) && '' !== (string) $row['to_status']
			? ShipmentStatus::tryFromMachineCode( (string) $row['to_status'] )
			: null;

		if ( ( isset( $row['from_status'] ) && '' !== (string) $row['from_status'] && null === $from )
			|| ( isset( $row['to_status'] ) && '' !== (string) $row['to_status'] && null === $to ) ) {
			throw new \RuntimeException( 'Persisted shipment event status is not a recognised machine code.' );
		}

		return new ShipmentEvent(
			(int) ( $row['id'] ?? 0 ),
			(int) ( $row['shipment_id'] ?? 0 ),
			$event_type,
			$from,
			$to,
			$this->nullable_string( $row['public_note'] ?? null ),
			$this->nullable_string( $row['internal_note'] ?? null ),
			$this->nullable_int( $row['actor_user_id'] ?? null ),
			$source,
			(string) ( $row['event_at'] ?? '' ),
			(string) ( $row['created_at'] ?? '' )
		);
	}

	private function is_duplicate_key_error(): bool {
		global $wpdb;

		$error = strtolower( (string) ( $wpdb->last_error ?? '' ) );

		return str_contains( $error, 'duplicate' ) || str_contains( $error, 'unique constraint' );
	}

	private function nullable_string( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}

		$string = trim( (string) $value );

		return '' === $string ? null : $string;
	}

	private function nullable_int( mixed $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return (int) $value;
	}

	private function like_prefix( string $term ): string {
		global $wpdb;

		$escaped = method_exists( $wpdb, 'esc_like' )
			? (string) $wpdb->esc_like( $term )
			: addcslashes( $term, "_%\\" );

		return $escaped . '%';
	}
}
