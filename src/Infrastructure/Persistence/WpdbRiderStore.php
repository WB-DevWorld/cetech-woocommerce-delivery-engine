<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Domain\Rider\Rider;
use CetechDeliveryEngine\Domain\Rider\RiderDelivery;
use CetechDeliveryEngine\Domain\Rider\RiderStore;

/** Each rule about who may change a row is part of the UPDATE itself, so two people at once can't both win. */
final class WpdbRiderStore implements RiderStore {

	public function riders(): array {
		return array_map( self::to_rider( ... ), $this->rows( 'SELECT * FROM `' . self::riders_table() . '` ORDER BY active DESC, name ASC, id ASC' ) );
	}

	public function rider( int $rider_id ): ?Rider {
		$rows = $this->rows( 'SELECT * FROM `' . self::riders_table() . '` WHERE id = %d', $rider_id );

		return isset( $rows[0] ) ? self::to_rider( $rows[0] ) : null;
	}

	public function add( string $name, string $phone ): int {
		global $wpdb;

		$now = self::now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( 1 !== $wpdb->insert( self::riders_table(), [ 'name' => $name, 'phone' => $phone, 'created_at' => $now, 'updated_at' => $now ], [ '%s', '%s', '%s', '%s' ] ) ) {
			throw new \RuntimeException( 'Riders could not be saved.' );
		}

		return (int) $wpdb->insert_id;
	}

	public function update( int $rider_id, string $name, string $phone, bool $active ): void {
		$stop = $active ? '' : ', link_version = link_version + 1, link_expires_at = NULL';
		$this->write( 'UPDATE `' . self::riders_table() . "` SET name = %s, phone = %s, active = %d{$stop}, updated_at = %s WHERE id = %d", $name, $phone, $active ? 1 : 0, self::now(), $rider_id );
	}

	public function renew_link( int $rider_id, ?\DateTimeImmutable $expires_at ): void {
		$until = null === $expires_at ? 'NULL' : '%s';
		$args  = null === $expires_at ? [] : [ $expires_at->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) ];
		$this->write( 'UPDATE `' . self::riders_table() . "` SET link_version = link_version + 1, link_expires_at = {$until}, updated_at = %s WHERE id = %d", ...[ ...$args, self::now(), $rider_id ] );
	}

	public function assign( int $shipment_id, int $rider_id, ?int $user_id ): bool {
		$this->write(
			'INSERT INTO `' . self::deliveries_table() . '` (shipment_id, rider_id, assigned_by, assigned_at) VALUES (%d, %d, %d, %s)'
				. ' ON DUPLICATE KEY UPDATE assigned_by = IF(cash_collected IS NULL, VALUES(assigned_by), assigned_by), assigned_at = IF(cash_collected IS NULL, VALUES(assigned_at), assigned_at), rider_id = IF(cash_collected IS NULL, VALUES(rider_id), rider_id)',
			$shipment_id,
			$rider_id,
			(int) $user_id,
			self::now()
		);

		return $rider_id === $this->delivery( $shipment_id )?->rider_id;
	}

	public function unassign( int $shipment_id ): bool {
		return $this->write( 'DELETE FROM `' . self::deliveries_table() . '` WHERE shipment_id = %d AND cash_collected IS NULL', $shipment_id ) > 0;
	}

	public function delivery( int $shipment_id ): ?RiderDelivery {
		return $this->deliveries( [ $shipment_id ] )[ $shipment_id ] ?? null;
	}

	public function deliveries( array $shipment_ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $shipment_ids ) ) );
		if ( [] === $ids ) {
			return [];
		}

		return self::to_deliveries( $this->rows( 'SELECT * FROM `' . self::deliveries_table() . '` WHERE shipment_id IN (' . implode( ',', $ids ) . ')' ) );
	}

	public function deliveries_of( int $rider_id, int $limit ): array {
		return self::to_deliveries( $this->rows( 'SELECT * FROM `' . self::deliveries_table() . '` WHERE rider_id = %d ORDER BY id DESC LIMIT %d', $rider_id, $limit ) );
	}

	public function cash_held( int $rider_id ): array {
		return self::to_deliveries( $this->rows( 'SELECT * FROM `' . self::deliveries_table() . '` WHERE rider_id = %d AND handed_in_at IS NULL AND cash_collected IS NOT NULL ORDER BY cash_recorded_at, id', $rider_id ) );
	}

	public function record_cash( int $shipment_id, int $rider_id, string $currency_code, string $due, string $collected ): bool {
		$this->write(
			'UPDATE `' . self::deliveries_table() . '` SET currency_code = %s, cash_due = %s, cash_collected = %s, cash_recorded_at = %s WHERE shipment_id = %d AND rider_id = %d AND handed_in_at IS NULL',
			$currency_code,
			$due,
			$collected,
			self::now(),
			$shipment_id,
			$rider_id
		);
		// The same values within one second change no row, so the row itself is asked.
		$saved = $this->delivery( $shipment_id );

		return null !== $saved && $rider_id === $saved->rider_id && null === $saved->handed_in_at && null !== $saved->cash_collected && (float) $saved->cash_collected === (float) $collected;
	}

	public function clear_cash( int $shipment_id, int $rider_id ): void {
		$this->write( 'UPDATE `' . self::deliveries_table() . '` SET cash_due = NULL, cash_collected = NULL, cash_recorded_at = NULL WHERE shipment_id = %d AND rider_id = %d AND handed_in_at IS NULL', $shipment_id, $rider_id );
	}

	public function correct_cash( int $shipment_id, int $rider_id, string $collected ): bool {
		return $this->write( 'UPDATE `' . self::deliveries_table() . '` SET cash_collected = %s WHERE shipment_id = %d AND rider_id = %d AND handed_in_at IS NULL AND cash_collected IS NOT NULL', $collected, $shipment_id, $rider_id ) > 0;
	}

	public function hand_in( int $rider_id, array $amounts, ?int $user_id ): int {
		$marked = 0;
		foreach ( $amounts as $shipment_id => $amount ) {
			$marked += $this->write(
				'UPDATE `' . self::deliveries_table() . '` SET handed_in_at = %s, handed_in_by = %d WHERE shipment_id = %d AND rider_id = %d AND handed_in_at IS NULL AND cash_collected = CAST(%s AS DECIMAL(18,6))',
				self::now(),
				(int) $user_id,
				(int) $shipment_id,
				$rider_id,
				$amount
			);
		}

		return $marked;
	}

	/** @param array<string, mixed> $row */
	private static function to_rider( array $row ): Rider {
		return new Rider(
			(int) $row['id'],
			(string) $row['name'],
			(string) $row['phone'],
			1 === (int) $row['active'],
			(int) $row['link_version'],
			null === $row['link_expires_at'] ? null : new \DateTimeImmutable( (string) $row['link_expires_at'], new \DateTimeZone( 'UTC' ) )
		);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return array<int, RiderDelivery>
	 */
	private static function to_deliveries( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$id         = (int) $row['shipment_id'];
			$out[ $id ] = new RiderDelivery( $id, (int) $row['rider_id'], (string) $row['currency_code'], $row['cash_due'], $row['cash_collected'], $row['cash_recorded_at'], $row['handed_in_at'] );
		}

		return $out;
	}

	/** @return list<array<string, mixed>> */
	private function rows( string $sql, mixed ...$args ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( [] === $args ? $sql : $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Riders could not be read.' );
		}

		return $rows;
	}

	private function write( string $sql, mixed ...$args ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$changed = $wpdb->query( $wpdb->prepare( $sql, ...$args ) );
		if ( false === $changed ) {
			throw new \RuntimeException( 'Riders could not be saved.' );
		}

		return (int) $changed;
	}

	private static function riders_table(): string {
		return TableNames::for( RiderSchema::RIDERS );
	}

	private static function deliveries_table(): string {
		return TableNames::for( RiderSchema::DELIVERIES );
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
