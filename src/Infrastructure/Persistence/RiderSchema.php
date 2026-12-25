<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

/** Schema 15: riders, and the deliveries and cash each of them has. No existing table changes. */
final class RiderSchema {

	public const VERSION = '15';

	public const MIGRATION_ID = '20261225030000_create_rider_tables';

	public const RIDERS = 'riders';

	public const DELIVERIES = 'rider_deliveries';

	public const SUFFIXES = [ self::RIDERS, self::DELIVERIES ];

	public const COLUMNS = [
		self::RIDERS     => [ 'id', 'name', 'phone', 'active', 'link_version', 'link_expires_at', 'created_at', 'updated_at' ],
		self::DELIVERIES => [ 'id', 'shipment_id', 'rider_id', 'assigned_by', 'assigned_at', 'currency_code', 'cash_due', 'cash_collected', 'cash_recorded_at', 'handed_in_at', 'handed_in_by' ],
	];

	public const INDEXES = [
		self::RIDERS     => [ 'PRIMARY' ],
		self::DELIVERIES => [ 'PRIMARY', 'shipment', 'rider_cash' ],
	];

	private function __construct() {
	}

	/** @return array<string, string> dbDelta statements keyed by table suffix. */
	public static function create_table_statements( string $charset_collate, string $prefix ): array {
		if ( 1 !== preg_match( '/\A[a-zA-Z0-9_]+\z/D', $prefix ) || strlen( $prefix . self::DELIVERIES ) > 64 ) {
			throw new \InvalidArgumentException( 'Invalid rider table prefix.' );
		}
		$riders     = $prefix . self::RIDERS;
		$deliveries = $prefix . self::DELIVERIES;

		return [
			self::RIDERS     => "CREATE TABLE {$riders} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  phone varchar(40) NOT NULL DEFAULT '',
  active tinyint(1) unsigned NOT NULL DEFAULT 1,
  link_version int(10) unsigned NOT NULL DEFAULT 0,
  link_expires_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id)
) ENGINE=InnoDB {$charset_collate};",
			self::DELIVERIES => "CREATE TABLE {$deliveries} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  shipment_id bigint(20) unsigned NOT NULL,
  rider_id bigint(20) unsigned NOT NULL,
  assigned_by bigint(20) unsigned DEFAULT NULL,
  assigned_at datetime NOT NULL,
  currency_code char(3) NOT NULL DEFAULT '',
  cash_due decimal(18,6) DEFAULT NULL,
  cash_collected decimal(18,6) DEFAULT NULL,
  cash_recorded_at datetime DEFAULT NULL,
  handed_in_at datetime DEFAULT NULL,
  handed_in_by bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY shipment (shipment_id),
  KEY rider_cash (rider_id, handed_in_at)
) ENGINE=InnoDB {$charset_collate};",
		];
	}
}
