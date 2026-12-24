<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

/** Schema 14: pickup schedules and the collection days orders hold. No existing table changes. */
final class PickupScheduleSchema {

	public const VERSION = '14';

	public const MIGRATION_ID = '20261222140000_create_pickup_schedule_tables';

	public const SCHEDULES = 'pickup_schedules';

	public const RESERVATIONS = 'pickup_reservations';

	public const SUFFIXES = [ self::SCHEDULES, self::RESERVATIONS ];

	public const COLUMNS = [
		self::SCHEDULES    => [ 'id', 'pickup_location_id', 'timezone', 'weekly_hours', 'closures', 'daily_capacity', 'preparation_days', 'booking_window_days', 'created_at', 'updated_at' ],
		self::RESERVATIONS => [ 'id', 'order_id', 'pickup_location_id', 'collection_date', 'state', 'held_until', 'created_at', 'updated_at' ],
	];

	public const INDEXES = [
		self::SCHEDULES    => [ 'PRIMARY', 'pickup_location' ],
		self::RESERVATIONS => [ 'PRIMARY', 'order_location', 'location_day' ],
	];

	private function __construct() {
	}

	/** @return array<string, string> dbDelta statements keyed by table suffix. */
	public static function create_table_statements( string $charset_collate, string $prefix ): array {
		if ( 1 !== preg_match( '/\A[a-zA-Z0-9_]+\z/D', $prefix ) || strlen( $prefix . self::RESERVATIONS ) > 64 ) {
			throw new \InvalidArgumentException( 'Invalid pickup schedule table prefix.' );
		}
		$schedules    = $prefix . self::SCHEDULES;
		$reservations = $prefix . self::RESERVATIONS;

		return [
			self::SCHEDULES    => "CREATE TABLE {$schedules} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  pickup_location_id bigint(20) unsigned NOT NULL,
  timezone varchar(64) DEFAULT NULL,
  weekly_hours longtext DEFAULT NULL,
  closures longtext DEFAULT NULL,
  daily_capacity int(10) unsigned DEFAULT NULL,
  preparation_days smallint(5) unsigned DEFAULT NULL,
  booking_window_days smallint(5) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY pickup_location (pickup_location_id)
) ENGINE=InnoDB {$charset_collate};",
			self::RESERVATIONS => "CREATE TABLE {$reservations} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  pickup_location_id bigint(20) unsigned NOT NULL,
  collection_date date NOT NULL,
  state varchar(20) NOT NULL,
  held_until datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY order_location (order_id, pickup_location_id),
  KEY location_day (pickup_location_id, collection_date, state)
) ENGINE=InnoDB {$charset_collate};",
		];
	}
}
