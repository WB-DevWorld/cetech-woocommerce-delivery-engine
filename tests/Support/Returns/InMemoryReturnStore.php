<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Returns;

use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;

/** Follows the rules of WpdbReturnStore, which ReturnStoreRealDatabaseTest checks on a real database. */
final class InMemoryReturnStore implements ReturnStore {

	/** @var array<int, GoodsReturn> */
	private array $rows = [];

	public function add( GoodsReturn $draft, array $available ): ?int {
		$asked = array_filter( $this->for_shipment( $draft->shipment_id ), static fn ( GoodsReturn $row ): bool => ReturnStatus::Requested === $row->status );
		if ( ! $this->has_room( $draft, $available ) || ( ReturnStatus::Requested === $draft->status && [] !== $asked ) ) {
			return null;
		}
		$id                = count( $this->rows ) + 1;
		$this->rows[ $id ] = new GoodsReturn( ...array_merge( get_object_vars( $draft ), [ 'id' => $id ] ) );

		return $id;
	}

	public function find( int $id ): ?GoodsReturn {
		return $this->rows[ $id ] ?? null;
	}

	public function for_order( int $order_id ): array {
		return array_values( array_filter( $this->rows, static fn ( GoodsReturn $row ): bool => $row->order_id === $order_id ) );
	}

	public function for_shipment( int $shipment_id ): array {
		return array_values( array_filter( $this->rows, static fn ( GoodsReturn $row ): bool => $row->shipment_id === $shipment_id ) );
	}

	public function with_status( array $statuses, int $limit, bool $newest_first = false ): array {
		$rows = array_values( array_filter( $this->rows, static fn ( GoodsReturn $row ): bool => in_array( $row->status, $statuses, true ) ) );

		return array_slice( $newest_first ? array_reverse( $rows ) : $rows, 0, $limit );
	}

	public function save( GoodsReturn $changed, ?array $available = null ): bool {
		if ( $changed->revision !== ( $this->rows[ $changed->id ]->revision ?? null ) || ( null !== $available && ! $this->has_room( $changed, $available ) ) ) {
			return false;
		}
		$this->rows[ $changed->id ] = new GoodsReturn( ...array_merge( get_object_vars( $changed ), [ 'revision' => $changed->revision + 1 ] ) );

		return true;
	}

	/** @param array<int, int> $available */
	private function has_room( GoodsReturn $return, array $available ): bool {
		foreach ( $this->for_shipment( $return->shipment_id ) as $other ) {
			foreach ( ReturnStatus::Cancelled === $other->status || $other->id === $return->id ? [] : $other->items as $item ) {
				$available[ $item->order_item_id ] = ( $available[ $item->order_item_id ] ?? 0 ) - $item->counted();
			}
		}
		foreach ( $return->items as $item ) {
			if ( $item->counted() > ( $available[ $item->order_item_id ] ?? 0 ) ) {
				return false;
			}
		}

		return true;
	}
}
