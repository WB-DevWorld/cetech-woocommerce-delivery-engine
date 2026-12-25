<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Rider;

interface RiderStore {

	/** @return list<Rider> By name, active riders first. */
	public function riders(): array;

	public function rider( int $rider_id ): ?Rider;

	public function add( string $name, string $phone ): int;

	/** Making a rider inactive also ends their link. */
	public function update( int $rider_id, string $name, string $phone, bool $active ): void;

	/** Starts a new link and ends the earlier one. Null ends it without a new one. */
	public function renew_link( int $rider_id, ?\DateTimeImmutable $expires_at ): void;

	/**
	 * Gives a delivery to a rider, also when another rider had it. False once cash was recorded for
	 * it, because that cash belongs to the rider who collected it.
	 */
	public function assign( int $shipment_id, int $rider_id, ?int $user_id ): bool;

	/** False when the delivery has no rider, or cash was recorded for it. */
	public function unassign( int $shipment_id ): bool;

	public function delivery( int $shipment_id ): ?RiderDelivery;

	/**
	 * @param list<int> $shipment_ids
	 * @return array<int, RiderDelivery> Keyed by shipment id.
	 */
	public function deliveries( array $shipment_ids ): array;

	/** @return array<int, RiderDelivery> The rider's newest deliveries, keyed by shipment id. */
	public function deliveries_of( int $rider_id, int $limit ): array;

	/** @return array<int, RiderDelivery> Every delivery whose cash is recorded and not yet handed in. */
	public function cash_held( int $rider_id ): array;

	/** False when the delivery is no longer this rider's, or its cash was already handed in. */
	public function record_cash( int $shipment_id, int $rider_id, string $currency_code, string $due, string $collected ): bool;

	/** Takes back a record whose delivery could not be saved. */
	public function clear_cash( int $shipment_id, int $rider_id ): void;

	/** Staff correction of a wrong amount. False when there is no cash record that can still change. */
	public function correct_cash( int $shipment_id, int $rider_id, string $collected ): bool;

	/**
	 * Marks cash as received from the rider.
	 *
	 * @param array<int, string> $amounts Shipment id => the amount staff saw. A row whose amount changed meanwhile is left.
	 * @return int How many were marked.
	 */
	public function hand_in( int $rider_id, array $amounts, ?int $user_id ): int;
}
