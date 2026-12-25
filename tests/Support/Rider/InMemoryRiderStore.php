<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rider;

use CetechDeliveryEngine\Domain\Rider\Rider;
use CetechDeliveryEngine\Domain\Rider\RiderDelivery;
use CetechDeliveryEngine\Domain\Rider\RiderStore;

/** Follows the rules of WpdbRiderStore, which RiderStoreRealDatabaseTest checks on a real database. */
final class InMemoryRiderStore implements RiderStore {

	public const RECORDED_AT = '2026-12-25 09:00:00';

	/** @var array<int, Rider> */
	private array $riders = [];

	/** @var array<int, RiderDelivery> */
	private array $deliveries = [];

	public function riders(): array {
		return array_values( $this->riders );
	}

	public function rider( int $rider_id ): ?Rider {
		return $this->riders[ $rider_id ] ?? null;
	}

	public function add( string $name, string $phone ): int {
		$id                  = count( $this->riders ) + 1;
		$this->riders[ $id ] = new Rider( $id, $name, $phone, true, 0, null );

		return $id;
	}

	public function update( int $rider_id, string $name, string $phone, bool $active ): void {
		$old                       = $this->riders[ $rider_id ];
		$this->riders[ $rider_id ] = new Rider( $rider_id, $name, $phone, $active, $old->link_version + ( $active ? 0 : 1 ), $active ? $old->link_expires_at : null );
	}

	public function renew_link( int $rider_id, ?\DateTimeImmutable $expires_at ): void {
		$old                       = $this->riders[ $rider_id ];
		$this->riders[ $rider_id ] = new Rider( $rider_id, $old->name, $old->phone, $old->active, $old->link_version + 1, $expires_at );
	}

	public function assign( int $shipment_id, int $rider_id, ?int $user_id ): bool {
		if ( null !== $this->delivery( $shipment_id )?->cash_collected ) {
			return $rider_id === $this->deliveries[ $shipment_id ]->rider_id;
		}
		$this->deliveries[ $shipment_id ] = new RiderDelivery( $shipment_id, $rider_id, '', null, null, null, null );

		return true;
	}

	public function unassign( int $shipment_id ): bool {
		if ( ! isset( $this->deliveries[ $shipment_id ] ) || null !== $this->deliveries[ $shipment_id ]->cash_collected ) {
			return false;
		}
		unset( $this->deliveries[ $shipment_id ] );

		return true;
	}

	public function delivery( int $shipment_id ): ?RiderDelivery {
		return $this->deliveries[ $shipment_id ] ?? null;
	}

	public function deliveries( array $shipment_ids ): array {
		return array_intersect_key( $this->deliveries, array_flip( $shipment_ids ) );
	}

	public function deliveries_of( int $rider_id, int $limit ): array {
		return array_slice( array_reverse( array_filter( $this->deliveries, static fn ( RiderDelivery $row ): bool => $row->rider_id === $rider_id ), true ), 0, $limit, true );
	}

	public function cash_held( int $rider_id ): array {
		return array_filter( $this->deliveries_of( $rider_id, PHP_INT_MAX ), static fn ( RiderDelivery $row ): bool => null !== $row->cash_collected && null === $row->handed_in_at );
	}

	public function record_cash( int $shipment_id, int $rider_id, string $currency_code, string $due, string $collected ): bool {
		if ( ! $this->may_change( $shipment_id, $rider_id ) ) {
			return false;
		}
		$this->deliveries[ $shipment_id ] = new RiderDelivery( $shipment_id, $rider_id, $currency_code, $due, $collected, self::RECORDED_AT, null );

		return true;
	}

	public function clear_cash( int $shipment_id, int $rider_id ): void {
		if ( $this->may_change( $shipment_id, $rider_id ) ) {
			$this->deliveries[ $shipment_id ] = new RiderDelivery( $shipment_id, $rider_id, $this->deliveries[ $shipment_id ]->currency_code, null, null, null, null );
		}
	}

	public function correct_cash( int $shipment_id, int $rider_id, string $collected ): bool {
		$row = $this->delivery( $shipment_id );
		if ( ! $this->may_change( $shipment_id, $rider_id ) || null === $row?->cash_collected || (float) $row->cash_collected === (float) $collected ) {
			return false;
		}

		return $this->record_cash( $shipment_id, $rider_id, $row->currency_code, (string) $row->cash_due, $collected );
	}

	public function hand_in( int $rider_id, array $amounts, ?int $user_id ): int {
		$marked = 0;
		foreach ( $amounts as $shipment_id => $amount ) {
			$row = $this->delivery( $shipment_id );
			if ( null !== $row && $this->may_change( $shipment_id, $rider_id ) && null !== $row->cash_collected && (float) $row->cash_collected === (float) $amount ) {
				$this->deliveries[ $shipment_id ] = new RiderDelivery( $shipment_id, $rider_id, $row->currency_code, $row->cash_due, $row->cash_collected, $row->cash_recorded_at, self::RECORDED_AT );
				++$marked;
			}
		}

		return $marked;
	}

	private function may_change( int $shipment_id, int $rider_id ): bool {
		$row = $this->delivery( $shipment_id );

		return null !== $row && $rider_id === $row->rider_id && null === $row->handed_in_at;
	}
}
