<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Returns;

interface ReturnStore {

	/**
	 * Saves a new return with its items, or nothing at all.
	 *
	 * @param array<int, int> $available Order item id => how many were in the shipment. Goods in other returns that are not cancelled count against it.
	 * @return int|null The new id, or null when more would come back than was sent, or when the customer already waits for an answer about the same shipment.
	 */
	public function add( GoodsReturn $draft, array $available ): ?int;

	public function find( int $id ): ?GoodsReturn;

	/** @return list<GoodsReturn> Oldest first. */
	public function for_order( int $order_id ): array;

	/** @return list<GoodsReturn> Oldest first. */
	public function for_shipment( int $shipment_id ): array;

	/**
	 * @param list<ReturnStatus> $statuses
	 * @return list<GoodsReturn>
	 */
	public function with_status( array $statuses, int $limit, bool $newest_first = false ): array;

	/**
	 * Saves status, way back, payer, notes, outcome, refund, times and what arrived, when the stored record is still the
	 * one $changed was made from (same revision). The items themselves stay as they were agreed.
	 *
	 * @param array<int, int>|null $available As for add(). Needed when the return will count more goods than it does now.
	 * @return bool False when someone else changed it first, or when more would come back than was sent. Nothing is saved then.
	 */
	public function save( GoodsReturn $changed, ?array $available = null ): bool;
}
