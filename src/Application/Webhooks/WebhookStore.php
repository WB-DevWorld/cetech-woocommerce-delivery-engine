<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Webhooks;

/** Subscriptions and their deliveries. Every method throws on a storage failure. */
interface WebhookStore {

	public const PENDING   = 'pending';
	public const DELIVERED = 'delivered';
	/** Given up on. Kept for staff to inspect and retry. */
	public const DEAD      = 'dead';

	/** @param list<string> $event_types */
	public function add( string $label, string $url, array $event_types, string $site_hash, string $sealed_secret ): int;

	public function find( int $id ): ?WebhookSubscription;

	/** @return list<WebhookSubscription> */
	public function subscriptions(): array;

	/** Disabling also gives up on the subscription's pending deliveries. */
	public function set_state( int $id, string $state ): void;

	public function set_site( int $id, string $site_hash ): void;

	public function set_secret( int $id, string $sealed_secret, ?string $previous_sealed, ?string $previous_until ): void;

	/** Queues one delivery per interested subscription for events not yet queued. @return int Events handled. */
	public function fan_out( int $limit ): int;

	/**
	 * Due deliveries of one subscription, oldest event first.
	 *
	 * @return list<array{id: int, attempts: int, event_id: string, payload: string}>
	 */
	public function due( int $subscription_id, int $now, int $limit ): array;

	/** Takes a due delivery for one attempt, until `$lease_until`. Null when another worker has it. */
	public function claim( int $delivery_id, int $now, int $lease_until ): ?string;

	public function mark_delivered( int $delivery_id, string $lease, int $response_code, int $now ): void;

	/** Schedules another attempt, or gives up when `$retry_at` is null. */
	public function mark_failed( int $delivery_id, string $lease, ?int $response_code, string $error, ?int $retry_at, int $now ): void;

	/** Puts a dead delivery back in the queue. False when it is not dead or its webhook is disabled. */
	public function requeue( int $delivery_id, int $now ): bool;

	/** @return list<array<string, mixed>> Newest first, without payloads. */
	public function deliveries( ?string $state, int $limit ): array;
}
