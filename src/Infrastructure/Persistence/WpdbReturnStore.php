<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Application\Returns\ReturnChoices;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ItemCondition;
use CetechDeliveryEngine\Domain\Returns\ReturnItem;
use CetechDeliveryEngine\Domain\Returns\ReturnOutcome;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;

final class WpdbReturnStore implements ReturnStore {

	public function __construct( private readonly ReturnChoices $choices = new ReturnChoices() ) {
	}

	public function add( GoodsReturn $draft, array $available ): ?int {
		return self::in_transaction(
			function () use ( $draft, $available ): ?int {
				global $wpdb;

				if ( ! $this->has_room( $draft, $available ) || ( ReturnStatus::Requested === $draft->status && [] !== $this->rows( 'SELECT id FROM `' . self::returns_table() . '` WHERE shipment_id = %d AND status = %s AND method = %s LIMIT 1', $draft->shipment_id, ReturnStatus::Expected->value, GoodsReturn::NOT_AGREED ) ) ) {
					return null;
				}

				$this->insert(
					self::returns_table(),
					self::changing_fields( $draft ) + [
						'order_id'    => $draft->order_id,
						'shipment_id' => $draft->shipment_id,
						'revision'    => 1,
						'reason'      => '' === $draft->reason_key ? $draft->reason->value : $draft->reason_key,
						'created_by'  => $draft->created_by,
						'created_at'  => $draft->created_at,
					]
				);
				$id = (int) $wpdb->insert_id;
				foreach ( $draft->items as $item ) {
					$this->insert(
						self::items_table(),
						[
							'return_id'         => $id,
							'order_item_id'     => $item->order_item_id,
							'product_name'      => mb_substr( $item->name, 0, 255 ),
							'quantity'          => $item->quantity,
							'received_quantity' => $item->received,
							'item_condition'    => $item->condition?->value,
						]
					);
				}

				return $id;
			}
		);
	}

	public function find( int $id ): ?GoodsReturn {
		return $this->load( 'WHERE id = %d', $id )[0] ?? null;
	}

	public function for_order( int $order_id ): array {
		return $this->load( 'WHERE order_id = %d ORDER BY id', $order_id );
	}

	public function for_shipment( int $shipment_id ): array {
		return $this->load( 'WHERE shipment_id = %d ORDER BY id', $shipment_id );
	}

	public function with_status( array $statuses, int $limit, bool $newest_first = false ): array {
		if ( [] === $statuses ) {
			return [];
		}
		$where = [];
		$args  = [];
		foreach ( $statuses as $status ) {
			[ $sql, $values ] = match ( $status ) {
				ReturnStatus::Requested => [ '(status = %s AND method = %s)', [ ReturnStatus::Expected->value, GoodsReturn::NOT_AGREED ] ],
				ReturnStatus::Expected  => [ '(status = %s AND method <> %s)', [ $status->value, GoodsReturn::NOT_AGREED ] ],
				default                 => [ 'status = %s', [ $status->value ] ],
			};
			$where[] = $sql;
			$args    = [ ...$args, ...$values ];
		}

		return $this->load( 'WHERE (' . implode( ' OR ', $where ) . ') ORDER BY id ' . ( $newest_first ? 'DESC' : 'ASC' ) . ' LIMIT %d', ...[ ...$args, $limit ] );
	}

	public function save( GoodsReturn $changed, ?array $available = null ): bool {
		return self::in_transaction(
			function () use ( $changed, $available ): bool {
				if ( null !== $available && ! $this->has_room( $changed, $available ) ) {
					return false;
				}
				$fields = self::changing_fields( $changed );
				$set    = [];
				$values = [];
				foreach ( $fields as $column => $value ) {
					$set[] = $column . ' = ' . ( null === $value ? 'NULL' : '%s' );
					if ( null !== $value ) {
						$values[] = (string) $value;
					}
				}
				// The rule about who may change the row is part of the UPDATE, so two people at once can't both win.
				if ( 1 !== $this->write( 'UPDATE `' . self::returns_table() . '` SET ' . implode( ', ', $set ) . ', revision = revision + 1 WHERE id = %d AND revision = %d', ...[ ...$values, $changed->id, $changed->revision ] ) ) {
					return false;
				}
				foreach ( $changed->items as $item ) {
					$received  = null === $item->received ? 'NULL' : (string) $item->received;
					$condition = null === $item->condition ? 'NULL' : "'" . $item->condition->value . "'";
					$this->write( 'UPDATE `' . self::items_table() . "` SET received_quantity = {$received}, item_condition = {$condition} WHERE return_id = %d AND order_item_id = %d", $changed->id, $item->order_item_id );
				}

				return true;
			}
		);
	}

	/**
	 * Whether the goods of this return, next to the shipment's other returns, are no more than was sent.
	 * Call it first in a transaction: whoever asks about the same shipment at the same time waits until that ends.
	 *
	 * @param array<int, int> $available
	 */
	private function has_room( GoodsReturn $return, array $available ): bool {
		$this->rows( 'SELECT id FROM `' . TableNames::for( ShipmentSchema::SHIPMENTS_SUFFIX ) . '` WHERE id = %d FOR UPDATE', $return->shipment_id );
		$taken = [];
		foreach ( $this->rows( 'SELECT i.order_item_id, SUM(COALESCE(i.received_quantity, i.quantity)) AS total FROM `' . self::items_table() . '` i JOIN `' . self::returns_table() . '` r ON r.id = i.return_id WHERE r.shipment_id = %d AND r.status <> %s AND r.id <> %d GROUP BY i.order_item_id', $return->shipment_id, ReturnStatus::Cancelled->value, $return->id ) as $row ) {
			$taken[ (int) $row['order_item_id'] ] = (int) $row['total'];
		}
		foreach ( $return->items as $item ) {
			if ( $item->counted() > ( $available[ $item->order_item_id ] ?? 0 ) - ( $taken[ $item->order_item_id ] ?? 0 ) ) {
				return false;
			}
		}

		return true;
	}

	/** @return array<string, string|int|null> */
	private static function changing_fields( GoodsReturn $return ): array {
		return [
			// A request is kept as an expected return without a way back, because versions before dev.64 can't read an unknown status.
			'status'        => ReturnStatus::Requested === $return->status ? ReturnStatus::Expected->value : $return->status->value,
			'method'        => '' === $return->method_key ? $return->method->value : $return->method_key,
			'payer'         => $return->payer->value,
			'outcome'       => $return->outcome?->value,
			'refund_id'     => $return->refund_id,
			'customer_note' => '' === $return->customer_note ? null : $return->customer_note,
			'staff_note'    => '' === $return->staff_note ? null : $return->staff_note,
			'received_at'   => $return->received_at,
			'closed_at'     => $return->closed_at,
			'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
		];
	}

	/** @return list<GoodsReturn> */
	private function load( string $where, mixed ...$args ): array {
		$rows = $this->rows( 'SELECT * FROM `' . self::returns_table() . '` ' . $where, ...$args );
		if ( [] === $rows ) {
			return [];
		}
		$items = [];
		foreach ( $this->rows( 'SELECT * FROM `' . self::items_table() . '` WHERE return_id IN (' . implode( ',', array_map( intval( ... ), array_column( $rows, 'id' ) ) ) . ') ORDER BY id' ) as $row ) {
			$items[ (int) $row['return_id'] ][] = new ReturnItem(
				(int) $row['order_item_id'],
				(string) $row['product_name'],
				(int) $row['quantity'],
				null === $row['received_quantity'] ? null : (int) $row['received_quantity'],
				null === $row['item_condition'] ? null : ItemCondition::from( (string) $row['item_condition'] )
			);
		}

		return array_map(
			fn ( array $row ): GoodsReturn => new GoodsReturn(
				(int) $row['id'],
				(int) $row['order_id'],
				(int) $row['shipment_id'],
				(int) $row['revision'],
				ReturnStatus::Expected->value === $row['status'] && GoodsReturn::NOT_AGREED === $row['method'] ? ReturnStatus::Requested : ReturnStatus::from( (string) $row['status'] ),
				$this->choices->reason_kind( (string) $row['reason'] ),
				$this->choices->method_kind( (string) $row['method'] ),
				ReturnPayer::from( (string) $row['payer'] ),
				null === $row['outcome'] ? null : ReturnOutcome::from( (string) $row['outcome'] ),
				null === $row['refund_id'] ? null : (int) $row['refund_id'],
				(string) $row['customer_note'],
				(string) $row['staff_note'],
				null === $row['created_by'] ? null : (int) $row['created_by'],
				(string) $row['created_at'],
				null === $row['received_at'] ? null : (string) $row['received_at'],
				null === $row['closed_at'] ? null : (string) $row['closed_at'],
				$items[ (int) $row['id'] ] ?? [],
				(string) $row['reason'],
				(string) $row['method']
			),
			$rows
		);
	}

	/**
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	private static function in_transaction( callable $work ): mixed {
		if ( ! AbstractWpdbRepository::begin_shared_transaction() ) {
			throw new \RuntimeException( 'The return could not be saved.' );
		}
		try {
			$answer = $work();
			if ( ! AbstractWpdbRepository::commit_shared_transaction() ) {
				throw new \RuntimeException( 'The return could not be saved.' );
			}
		} catch ( \Throwable $error ) {
			AbstractWpdbRepository::rollback_shared_transaction();
			throw $error;
		}

		return $answer;
	}

	/** @param array<string, string|int|null> $row */
	private function insert( string $table, array $row ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( 1 !== $wpdb->insert( $table, $row ) ) {
			throw new \RuntimeException( 'The return could not be saved.' );
		}
	}

	/** @return list<array<string, mixed>> */
	private function rows( string $sql, mixed ...$args ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( [] === $args ? $sql : $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Returns could not be read.' );
		}

		return $rows;
	}

	private function write( string $sql, mixed ...$args ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$changed = $wpdb->query( $wpdb->prepare( $sql, ...$args ) );
		if ( false === $changed ) {
			throw new \RuntimeException( 'The return could not be saved.' );
		}

		return (int) $changed;
	}

	private static function returns_table(): string {
		return TableNames::for( ReturnSchema::RETURNS );
	}

	private static function items_table(): string {
		return TableNames::for( ReturnSchema::ITEMS );
	}
}
