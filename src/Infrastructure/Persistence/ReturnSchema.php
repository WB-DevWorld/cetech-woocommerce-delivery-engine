<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Core\Versioning\SchemaVersion;

/** Schema 16: goods that come back, and which items. No existing table changes. */
final class ReturnSchema {

	public const VERSION = '16';

	public const MIGRATION_ID = '20261225190000_create_return_tables';

	public const RETURNS = 'returns';

	public const ITEMS = 'return_items';

	public const SUFFIXES = [ self::RETURNS, self::ITEMS ];

	public const COLUMNS = [
		self::RETURNS => [ 'id', 'order_id', 'shipment_id', 'revision', 'status', 'reason', 'method', 'payer', 'outcome', 'refund_id', 'customer_note', 'staff_note', 'created_by', 'created_at', 'updated_at', 'received_at', 'closed_at' ],
		self::ITEMS   => [ 'id', 'return_id', 'order_item_id', 'product_name', 'quantity', 'received_quantity', 'item_condition' ],
	];

	public const INDEXES = [
		self::RETURNS => [ 'PRIMARY', 'order_id', 'shipment_id', 'status' ],
		self::ITEMS   => [ 'PRIMARY', 'return_line' ],
	];

	private function __construct() {
	}

	/** False between a plugin update and its database update, or when that update failed. */
	public static function is_ready(): bool {
		return version_compare( (string) get_option( SchemaVersion::OPTION_NAME, '0' ), self::VERSION, '>=' );
	}

	/** @return array<string, string> dbDelta statements keyed by table suffix. */
	public static function create_table_statements( string $charset_collate, string $prefix ): array {
		if ( 1 !== preg_match( '/\A[a-zA-Z0-9_]+\z/D', $prefix ) || strlen( $prefix . self::ITEMS ) > 64 ) {
			throw new \InvalidArgumentException( 'Invalid return table prefix.' );
		}
		$returns = $prefix . self::RETURNS;
		$items   = $prefix . self::ITEMS;

		return [
			self::RETURNS => "CREATE TABLE {$returns} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  shipment_id bigint(20) unsigned NOT NULL,
  revision int(10) unsigned NOT NULL DEFAULT 1,
  status varchar(20) NOT NULL,
  reason varchar(30) NOT NULL,
  method varchar(30) NOT NULL,
  payer varchar(20) NOT NULL DEFAULT '',
  outcome varchar(30) DEFAULT NULL,
  refund_id bigint(20) unsigned DEFAULT NULL,
  customer_note text DEFAULT NULL,
  staff_note text DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  received_at datetime DEFAULT NULL,
  closed_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY order_id (order_id),
  KEY shipment_id (shipment_id),
  KEY status (status, id)
) ENGINE=InnoDB {$charset_collate};",
			self::ITEMS   => "CREATE TABLE {$items} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  return_id bigint(20) unsigned NOT NULL,
  order_item_id bigint(20) unsigned NOT NULL,
  product_name varchar(255) NOT NULL DEFAULT '',
  quantity int(10) unsigned NOT NULL,
  received_quantity int(10) unsigned DEFAULT NULL,
  item_condition varchar(20) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY return_line (return_id, order_item_id)
) ENGINE=InnoDB {$charset_collate};",
		];
	}
}
