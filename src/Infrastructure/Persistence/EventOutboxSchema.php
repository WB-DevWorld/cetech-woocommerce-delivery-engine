<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

/**
 * Schema 13: the domain event outbox, webhook subscriptions and webhook deliveries.
 *
 * Additive. Nothing older reads these tables and the migration seeds no row. All times are UTC.
 */
final class EventOutboxSchema {

	public const MIGRATION_ID = '20261222130000_create_event_outbox_tables';
	public const VERSION = '13';

	public const OUTBOX_SUFFIX        = 'event_outbox';
	public const SUBSCRIPTIONS_SUFFIX = 'webhook_subscriptions';
	public const DELIVERIES_SUFFIX    = 'webhook_deliveries';

	/** @var list<string> */
	public const SUFFIXES = [ self::OUTBOX_SUFFIX, self::SUBSCRIPTIONS_SUFFIX, self::DELIVERIES_SUFFIX ];

	/** @var array<string, list<string>> Every index the runtime relies on, by table suffix. */
	public const INDEXES = [
		self::OUTBOX_SUFFIX        => [ 'PRIMARY', 'event_id', 'source_key', 'fan_out' ],
		self::SUBSCRIPTIONS_SUFFIX => [ 'PRIMARY', 'state' ],
		self::DELIVERIES_SUFFIX    => [ 'PRIMARY', 'event_subscription', 'due' ],
	];

	/** @var array<string, list<string>> */
	public const COLUMNS = [
		self::OUTBOX_SUFFIX        => [ 'id', 'event_id', 'source_key', 'event_type', 'payload', 'fanned_out', 'occurred_at', 'created_at' ],
		self::SUBSCRIPTIONS_SUFFIX => [ 'id', 'label', 'url', 'event_types', 'state', 'site_hash', 'secret', 'previous_secret', 'previous_secret_until', 'created_at', 'updated_at' ],
		self::DELIVERIES_SUFFIX    => [ 'id', 'outbox_id', 'subscription_id', 'state', 'attempts', 'next_attempt_at', 'lease_token', 'response_code', 'last_error', 'delivered_at', 'created_at', 'updated_at' ],
	];

	/**
	 * @return array<string, string> suffix => CREATE TABLE SQL
	 */
	public static function create_table_statements( string $charset_collate, string $qualified_prefix ): array {
		$outbox        = $qualified_prefix . self::OUTBOX_SUFFIX;
		$subscriptions = $qualified_prefix . self::SUBSCRIPTIONS_SUFFIX;
		$deliveries    = $qualified_prefix . self::DELIVERIES_SUFFIX;

		return [
			self::OUTBOX_SUFFIX        => "CREATE TABLE {$outbox} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event_id varchar(64) NOT NULL,
				source_key varchar(191) NOT NULL,
				event_type varchar(64) NOT NULL,
				payload longtext NOT NULL,
				fanned_out tinyint(1) unsigned NOT NULL DEFAULT 0,
				occurred_at datetime NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY event_id (event_id),
				UNIQUE KEY source_key (source_key),
				KEY fan_out (fanned_out, id)
			) ENGINE=InnoDB {$charset_collate};",
			self::SUBSCRIPTIONS_SUFFIX => "CREATE TABLE {$subscriptions} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				label varchar(191) NOT NULL,
				url varchar(500) NOT NULL,
				event_types text NOT NULL,
				state varchar(16) NOT NULL,
				site_hash char(64) NOT NULL,
				secret text NOT NULL,
				previous_secret text DEFAULT NULL,
				previous_secret_until datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY state (state)
			) ENGINE=InnoDB {$charset_collate};",
			self::DELIVERIES_SUFFIX    => "CREATE TABLE {$deliveries} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				outbox_id bigint(20) unsigned NOT NULL,
				subscription_id bigint(20) unsigned NOT NULL,
				state varchar(16) NOT NULL,
				attempts int(10) unsigned NOT NULL DEFAULT 0,
				next_attempt_at datetime NOT NULL,
				lease_token varchar(64) DEFAULT NULL,
				response_code int(10) unsigned DEFAULT NULL,
				last_error varchar(64) DEFAULT NULL,
				delivered_at datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY event_subscription (outbox_id, subscription_id),
				KEY due (subscription_id, state, next_attempt_at)
			) ENGINE=InnoDB {$charset_collate};",
		];
	}
}
