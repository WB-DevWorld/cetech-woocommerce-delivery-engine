<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Domain\Configuration\CatalogReadinessSignal;
use CetechDeliveryEngine\Domain\Pickup\PickupRefusal;
use CetechDeliveryEngine\Domain\Pickup\PickupReservation;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Domain\Pickup\PickupScheduleStore;

/**
 * Pickup schedules and reservations in the plugin's own tables.
 *
 * A location's schedule row is the lock: locked() takes it FOR UPDATE, so orders for the last
 * place at one location are decided one after the other. The counts inside it are locking reads,
 * which see what the previous order committed whatever the session's isolation level.
 */
final class WpdbPickupScheduleStore implements PickupScheduleStore {

	private const HELD     = 'held';
	private const RELEASED = 'released';

	private bool $locking = false;

	public function schedules(): array {
		return $this->to_schedules( $this->rows( 'SELECT * FROM `' . TableNames::for( PickupScheduleSchema::SCHEDULES ) . '` ORDER BY pickup_location_id' ) );
	}

	public function save( PickupSchedule $schedule ): void {
		if ( $schedule->is_empty() ) {
			$this->delete_schedule( $schedule->location_id );

			return;
		}

		$table  = TableNames::for( PickupScheduleSchema::SCHEDULES );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$values = [
			'timezone'            => $schedule->timezone,
			'weekly_hours'        => null === $schedule->weekly ? null : self::encode( $schedule->weekly ),
			'closures'            => [] === $schedule->closures ? null : self::encode( $schedule->closures ),
			'daily_capacity'      => $schedule->daily_capacity,
			'preparation_days'    => $schedule->preparation_days,
			'booking_window_days' => $schedule->booking_window_days,
		];
		$columns = [ 'pickup_location_id' ];
		$sql     = [ '%d' ];
		$args    = [ $schedule->location_id ];
		$updates = [];
		foreach ( $values as $column => $value ) {
			$columns[] = $column;
			$sql[]     = null === $value ? 'NULL' : ( is_int( $value ) ? '%d' : '%s' );
			$updates[] = "{$column} = VALUES({$column})";
			if ( null !== $value ) {
				$args[] = $value;
			}
		}
		$this->write(
			"INSERT INTO `{$table}` (" . implode( ', ', $columns ) . ', created_at, updated_at) VALUES (' . implode( ', ', $sql ) . ', %s, %s) ON DUPLICATE KEY UPDATE ' . implode( ', ', $updates ) . ', updated_at = VALUES(updated_at)',
			...[ ...$args, $now, $now ]
		);
		CatalogReadinessSignal::changed( 'pickup_location' );
	}

	public function delete_schedule( int $location_id ): void {
		$this->write( 'DELETE FROM `' . TableNames::for( PickupScheduleSchema::SCHEDULES ) . '` WHERE pickup_location_id = %d', $location_id );
		CatalogReadinessSignal::changed( 'pickup_location' );
	}

	public function booked( int $location_id, string $from_date, \DateTimeImmutable $now, array $except_order_ids = [] ): array {
		$except = array_map( 'intval', [] === $except_order_ids ? [ 0 ] : $except_order_ids );
		$rows = $this->rows(
			'SELECT collection_date, order_id FROM `' . TableNames::for( PickupScheduleSchema::RESERVATIONS ) . '` WHERE pickup_location_id = %d AND collection_date >= %s AND state = %s AND order_id NOT IN (' . implode( ',', $except ) . ') AND (held_until IS NULL OR held_until > %s)' . ( $this->locking ? ' FOR UPDATE' : '' ),
			$location_id,
			$from_date,
			self::HELD,
			self::utc( $now )
		);

		return array_count_values( array_map( static fn ( array $row ): string => (string) $row['collection_date'], $rows ) );
	}

	public function reservations( int $order_id ): array {
		$out = [];
		foreach ( $this->rows( 'SELECT * FROM `' . TableNames::for( PickupScheduleSchema::RESERVATIONS ) . '` WHERE order_id = %d ORDER BY pickup_location_id' . ( $this->locking ? ' FOR UPDATE' : '' ), $order_id ) as $row ) {
			$out[ (int) $row['pickup_location_id'] ] = new PickupReservation(
				$order_id,
				(int) $row['pickup_location_id'],
				(string) $row['collection_date'],
				self::HELD === $row['state'],
				null === $row['held_until'] ? null : new \DateTimeImmutable( (string) $row['held_until'], new \DateTimeZone( 'UTC' ) )
			);
		}

		return $out;
	}

	public function locked( array $location_ids, callable $work ): mixed {
		$ids = array_values( array_unique( array_map( 'intval', $location_ids ) ) );
		sort( $ids );
		if ( [] === $ids ) {
			return $work( [] );
		}

		for ( $attempt = 1; ; ++$attempt ) {
			try {
				return AbstractWpdbRepository::run_shared_unit(
					function () use ( $ids, $work ): mixed {
						$this->locking = true;
						try {
							return $work( $this->to_schedules( $this->rows( 'SELECT * FROM `' . TableNames::for( PickupScheduleSchema::SCHEDULES ) . '` WHERE pickup_location_id IN (' . implode( ',', $ids ) . ') ORDER BY pickup_location_id FOR UPDATE' ) ) );
						} finally {
							$this->locking = false;
						}
					}
				);
			} catch ( PickupRefusal $refusal ) {
				throw $refusal;
			} catch ( \RuntimeException $error ) {
				// A deadlock or a lock wait timeout undid the whole unit, so it can run once more.
				if ( $attempt > 1 || AbstractWpdbRepository::shared_transaction_is_open() ) {
					throw $error;
				}
			}
		}
	}

	public function hold( PickupReservation $reservation ): void {
		$table = TableNames::for( PickupScheduleSchema::RESERVATIONS );
		$now   = gmdate( 'Y-m-d H:i:s' );
		$until = $reservation->held_until;
		$this->write(
			"INSERT INTO `{$table}` (order_id, pickup_location_id, collection_date, state, held_until, created_at, updated_at) VALUES (%d, %d, %s, %s, " . ( null === $until ? 'NULL' : '%s' ) . ', %s, %s)'
				. ' ON DUPLICATE KEY UPDATE collection_date = VALUES(collection_date), state = VALUES(state), held_until = VALUES(held_until), updated_at = VALUES(updated_at)',
			...[ $reservation->order_id, $reservation->location_id, $reservation->date, self::HELD, ...( null === $until ? [] : [ self::utc( $until ) ] ), $now, $now ]
		);
	}

	public function release( int $order_id, int $location_id ): void {
		$this->write(
			'UPDATE `' . TableNames::for( PickupScheduleSchema::RESERVATIONS ) . '` SET state = %s, held_until = NULL, updated_at = %s WHERE order_id = %d AND pickup_location_id = %d',
			self::RELEASED,
			gmdate( 'Y-m-d H:i:s' ),
			$order_id,
			$location_id
		);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return array<int, PickupSchedule>
	 */
	private function to_schedules( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$id         = (int) $row['pickup_location_id'];
			$out[ $id ] = new PickupSchedule(
				$id,
				null === $row['timezone'] ? null : (string) $row['timezone'],
				null === $row['weekly_hours'] ? null : json_decode( (string) $row['weekly_hours'], true, 8, JSON_THROW_ON_ERROR ),
				null === $row['closures'] ? [] : json_decode( (string) $row['closures'], true, 8, JSON_THROW_ON_ERROR ),
				self::int_or_null( $row['daily_capacity'] ),
				self::int_or_null( $row['preparation_days'] ),
				self::int_or_null( $row['booking_window_days'] )
			);
		}

		return $out;
	}

	/** @return list<array<string, mixed>> */
	private function rows( string $sql, mixed ...$args ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( [] === $args ? $sql : $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Pickup schedules could not be read.' );
		}

		return $rows;
	}

	private function write( string $sql, mixed ...$args ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		if ( false === $wpdb->query( $wpdb->prepare( $sql, ...$args ) ) ) {
			throw new \RuntimeException( 'Pickup schedules could not be saved.' );
		}
	}

	private static function encode( array $value ): string {
		return json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	private static function utc( \DateTimeImmutable $at ): string {
		return $at->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private static function int_or_null( mixed $value ): ?int {
		return null === $value ? null : (int) $value;
	}
}
