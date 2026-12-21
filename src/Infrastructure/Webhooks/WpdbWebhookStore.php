<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Webhooks;

use CetechDeliveryEngine\Application\Webhooks\WebhookStore;
use CetechDeliveryEngine\Application\Webhooks\WebhookSubscription;
use CetechDeliveryEngine\Infrastructure\Events\WpdbReads;
use CetechDeliveryEngine\Infrastructure\Persistence\EventOutboxSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;

/**
 * Subscriptions and deliveries through `$wpdb`. No statement needs a transaction: each change is
 * one conditional write, and a run cut off half-way is completed by the next one.
 */
final class WpdbWebhookStore implements WebhookStore {

	use WpdbReads;

	public function add( string $label, string $url, array $event_types, string $site_hash, string $sealed_secret ): int {
		$now   = self::utc( time() );
		$table = TableNames::for( EventOutboxSchema::SUBSCRIPTIONS_SUFFIX );
		$this->write(
			"INSERT INTO `{$table}` (`label`, `url`, `event_types`, `state`, `site_hash`, `secret`, `created_at`, `updated_at`) VALUES (%s, %s, %s, %s, %s, %s, %s, %s)",
			$label,
			$url,
			(string) wp_json_encode( $event_types ),
			WebhookSubscription::ACTIVE,
			$site_hash,
			$sealed_secret,
			$now,
			$now
		);

		return (int) $this->rows( 'SELECT LAST_INSERT_ID() AS `id`' )[0]['id'];
	}

	public function find( int $id ): ?WebhookSubscription {
		$table = TableNames::for( EventOutboxSchema::SUBSCRIPTIONS_SUFFIX );
		$rows  = $this->rows( "SELECT * FROM `{$table}` WHERE `id` = %d", $id );

		return [] === $rows ? null : self::hydrate( $rows[0] );
	}

	public function subscriptions(): array {
		$table = TableNames::for( EventOutboxSchema::SUBSCRIPTIONS_SUFFIX );

		return array_map( self::hydrate( ... ), $this->rows( "SELECT * FROM `{$table}` ORDER BY `id` ASC" ) );
	}

	public function set_state( int $id, string $state ): void {
		$now   = self::utc( time() );
		$table = TableNames::for( EventOutboxSchema::SUBSCRIPTIONS_SUFFIX );
		$this->write( "UPDATE `{$table}` SET `state` = %s, `updated_at` = %s WHERE `id` = %d", $state, $now, $id );
		if ( WebhookSubscription::DISABLED === $state ) {
			$deliveries = TableNames::for( EventOutboxSchema::DELIVERIES_SUFFIX );
			$this->write( "UPDATE `{$deliveries}` SET `state` = %s, `last_error` = 'webhook_disabled', `lease_token` = NULL, `updated_at` = %s WHERE `subscription_id` = %d AND `state` = %s", self::DEAD, $now, $id, self::PENDING );
		}
	}

	public function set_site( int $id, string $site_hash ): void {
		$table = TableNames::for( EventOutboxSchema::SUBSCRIPTIONS_SUFFIX );
		$this->write( "UPDATE `{$table}` SET `site_hash` = %s, `updated_at` = %s WHERE `id` = %d", $site_hash, self::utc( time() ), $id );
	}

	public function set_secret( int $id, string $sealed_secret, ?string $previous_sealed, ?string $previous_until ): void {
		$table = TableNames::for( EventOutboxSchema::SUBSCRIPTIONS_SUFFIX );
		// NULLIF: $wpdb->prepare() has no placeholder for NULL.
		$this->write(
			"UPDATE `{$table}` SET `secret` = %s, `previous_secret` = NULLIF(%s, ''), `previous_secret_until` = NULLIF(%s, ''), `updated_at` = %s WHERE `id` = %d",
			$sealed_secret,
			(string) $previous_sealed,
			(string) $previous_until,
			self::utc( time() ),
			$id
		);
	}

	public function fan_out( int $limit ): int {
		$outbox     = TableNames::for( EventOutboxSchema::OUTBOX_SUFFIX );
		$deliveries = TableNames::for( EventOutboxSchema::DELIVERIES_SUFFIX );
		$events     = $this->rows( "SELECT `id`, `event_type` FROM `{$outbox}` WHERE `fanned_out` = 0 ORDER BY `id` ASC LIMIT %d", $limit );
		if ( [] === $events ) {
			return 0;
		}
		$subscriptions = $this->subscriptions();
		$now           = self::utc( time() );
		foreach ( $events as $event ) {
			foreach ( $subscriptions as $subscription ) {
				if ( $subscription->wants( (string) $event['event_type'] ) ) {
					// Repeated after a cut-off run: the unique key keeps one delivery per receiver.
					$this->write(
						"INSERT IGNORE INTO `{$deliveries}` (`outbox_id`, `subscription_id`, `state`, `attempts`, `next_attempt_at`, `created_at`, `updated_at`) VALUES (%d, %d, %s, 0, %s, %s, %s)",
						(int) $event['id'],
						$subscription->id,
						self::PENDING,
						$now,
						$now,
						$now
					);
				}
			}
			$this->write( "UPDATE `{$outbox}` SET `fanned_out` = 1 WHERE `id` = %d", (int) $event['id'] );
		}

		return count( $events );
	}

	public function due( int $subscription_id, int $now, int $limit ): array {
		$outbox     = TableNames::for( EventOutboxSchema::OUTBOX_SUFFIX );
		$deliveries = TableNames::for( EventOutboxSchema::DELIVERIES_SUFFIX );

		return array_map(
			static fn ( array $row ): array => [
				'id'       => (int) $row['id'],
				'attempts' => (int) $row['attempts'],
				'event_id' => (string) $row['event_id'],
				'payload'  => (string) $row['payload'],
			],
			$this->rows(
				"SELECT d.`id`, d.`attempts`, o.`event_id`, o.`payload` FROM `{$deliveries}` d INNER JOIN `{$outbox}` o ON o.`id` = d.`outbox_id` WHERE d.`subscription_id` = %d AND d.`state` = %s AND d.`next_attempt_at` <= %s ORDER BY d.`outbox_id` ASC LIMIT %d",
				$subscription_id,
				self::PENDING,
				self::utc( $now ),
				$limit
			)
		);
	}

	public function claim( int $delivery_id, int $now, int $lease_until ): ?string {
		$table = TableNames::for( EventOutboxSchema::DELIVERIES_SUFFIX );
		$lease = bin2hex( random_bytes( 16 ) );

		return 1 === $this->write(
			"UPDATE `{$table}` SET `lease_token` = %s, `attempts` = `attempts` + 1, `next_attempt_at` = %s, `updated_at` = %s WHERE `id` = %d AND `state` = %s AND `next_attempt_at` <= %s",
			$lease,
			self::utc( $lease_until ),
			self::utc( $now ),
			$delivery_id,
			self::PENDING,
			self::utc( $now )
		) ? $lease : null;
	}

	public function mark_delivered( int $delivery_id, string $lease, int $response_code, int $now ): void {
		$table = TableNames::for( EventOutboxSchema::DELIVERIES_SUFFIX );
		$this->write(
			"UPDATE `{$table}` SET `state` = %s, `lease_token` = NULL, `response_code` = %d, `last_error` = NULL, `delivered_at` = %s, `updated_at` = %s WHERE `id` = %d AND `lease_token` = %s",
			self::DELIVERED,
			$response_code,
			self::utc( $now ),
			self::utc( $now ),
			$delivery_id,
			$lease
		);
	}

	public function mark_failed( int $delivery_id, string $lease, ?int $response_code, string $error, ?int $retry_at, int $now ): void {
		$table = TableNames::for( EventOutboxSchema::DELIVERIES_SUFFIX );
		$this->write(
			"UPDATE `{$table}` SET `state` = %s, `lease_token` = NULL, `response_code` = NULLIF(%d, 0), `last_error` = %s, `next_attempt_at` = %s, `updated_at` = %s WHERE `id` = %d AND `lease_token` = %s",
			null === $retry_at ? self::DEAD : self::PENDING,
			(int) $response_code,
			$error,
			self::utc( $retry_at ?? $now ),
			self::utc( $now ),
			$delivery_id,
			$lease
		);
	}

	public function requeue( int $delivery_id, int $now ): bool {
		$deliveries    = TableNames::for( EventOutboxSchema::DELIVERIES_SUFFIX );
		$subscriptions = TableNames::for( EventOutboxSchema::SUBSCRIPTIONS_SUFFIX );

		return 1 === $this->write(
			"UPDATE `{$deliveries}` SET `state` = %s, `attempts` = 0, `next_attempt_at` = %s, `updated_at` = %s WHERE `id` = %d AND `state` = %s AND `subscription_id` IN (SELECT `id` FROM `{$subscriptions}` WHERE `state` <> %s)",
			self::PENDING,
			self::utc( $now ),
			self::utc( $now ),
			$delivery_id,
			self::DEAD,
			WebhookSubscription::DISABLED
		);
	}

	public function deliveries( ?string $state, int $limit ): array {
		$outbox     = TableNames::for( EventOutboxSchema::OUTBOX_SUFFIX );
		$deliveries = TableNames::for( EventOutboxSchema::DELIVERIES_SUFFIX );
		$sql        = "SELECT d.`id`, d.`subscription_id` AS `webhook_id`, o.`event_id`, o.`event_type`, d.`state`, d.`attempts`, d.`response_code`, d.`last_error`, d.`next_attempt_at`, d.`delivered_at` FROM `{$deliveries}` d INNER JOIN `{$outbox}` o ON o.`id` = d.`outbox_id`";

		return null === $state
			? $this->rows( $sql . ' ORDER BY d.`id` DESC LIMIT %d', $limit )
			: $this->rows( $sql . ' WHERE d.`state` = %s ORDER BY d.`id` DESC LIMIT %d', $state, $limit );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function hydrate( array $row ): WebhookSubscription {
		$types = json_decode( (string) $row['event_types'], true );

		return new WebhookSubscription(
			(int) $row['id'],
			(string) $row['label'],
			(string) $row['url'],
			is_array( $types ) ? array_values( array_map( 'strval', $types ) ) : [],
			(string) $row['state'],
			(string) $row['site_hash'],
			(string) $row['secret'],
			isset( $row['previous_secret'] ) ? (string) $row['previous_secret'] : null,
			isset( $row['previous_secret_until'] ) ? (string) $row['previous_secret_until'] : null
		);
	}
}
