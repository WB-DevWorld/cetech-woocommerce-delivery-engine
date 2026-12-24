<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

/**
 * HQ's own tables. They exist only where HQ is activated and are not part of the plugin's numbered
 * migrations. Codes from other systems are compared byte for byte (utf8mb4_bin).
 */
final class Tables {

	/** One order per record and one record per quote are held here, by the unique keys, not by code. */
	private const CREATE = [
		'rule_sets'   => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, version VARCHAR(140) NOT NULL UNIQUE, document LONGTEXT NOT NULL, created_at DATETIME NOT NULL',
		'clients'     => "client_id VARCHAR(64) NOT NULL PRIMARY KEY, key_hash CHAR(64) NOT NULL UNIQUE, role VARCHAR(16) NOT NULL, channels LONGTEXT NOT NULL, secret TEXT NOT NULL, revoked TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL",
		'master_sets' => 'kind VARCHAR(32) NOT NULL PRIMARY KEY, source VARCHAR(140) NOT NULL, generated_at VARCHAR(40) NOT NULL',
		'masters'     => 'kind VARCHAR(32) NOT NULL, item_key VARCHAR(300) NOT NULL, item LONGTEXT NOT NULL, PRIMARY KEY (kind, item_key)',
		'quotes'      => 'quote_id VARCHAR(64) NOT NULL PRIMARY KEY, entry LONGTEXT NOT NULL, created_at DATETIME NOT NULL, KEY created_at (created_at)',
		'records'     => 'record_id VARCHAR(64) NOT NULL PRIMARY KEY, channel VARCHAR(140) NOT NULL, store_order_id VARCHAR(140) NOT NULL, quote_id VARCHAR(64) NOT NULL UNIQUE, record LONGTEXT NOT NULL, UNIQUE KEY one_per_order (channel, store_order_id)',
		'events'      => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, record_id VARCHAR(64) NOT NULL, event_id VARCHAR(140) NOT NULL, event LONGTEXT NOT NULL, UNIQUE KEY one_each (record_id, event_id)',
	];

	public static function install(): void {
		$database = new Database();
		foreach ( self::CREATE as $name => $columns ) {
			$database->run( sprintf( 'CREATE TABLE IF NOT EXISTS `%s` (%s) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin', $database->table( $name ), $columns ) );
		}
		add_option( Bootstrap::SWITCH, '0' );
	}
}
