<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Report;

/**
 * The stored facts behind the delivery report, for orders placed from one UTC time until just
 * before another. The number of database reads never depends on the number of orders.
 *
 * Money rows hold: id, status (without "wc-"), currency, total, shipping, shipping_tax, paid (0 or 1).
 */
interface DeliveryReportSource {

	/**
	 * Every order but drafts, binned orders and the separate orders for a delivery fee.
	 *
	 * @return list<array<string, mixed>> Money rows with created, fee_status and promise, by id.
	 */
	public function orders( string $from, string $until, int $limit ): array;

	/** @return array<int, array{delivery: bool, pickup: bool}> By order id, what the customer chose. */
	public function choices( string $from, string $until ): array;

	/** @return list<array<string, mixed>> Money rows with main_id, the order that the fee belongs to. */
	public function fee_orders( string $from, string $until ): array;

	/** @return list<array<string, mixed>> order_id (an order or a fee order), total, shipping, shipping_tax and named (0 or 1: it says what it is for). */
	public function refunds( string $from, string $until ): array;

	/** @return list<array<string, mixed>> id, order_id, delivery_group_id, status, delivered_at. Pickups are left out. */
	public function deliveries( string $from, string $until ): array;

	/** @return array<int, array{failed: int, sent: int, delivered_at: string|null}> By shipment id, from its history. A failure taken back by a correction is taken off. */
	public function history( string $from, string $until ): array;
}
