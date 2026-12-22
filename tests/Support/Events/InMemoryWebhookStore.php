<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Events;

use CetechDeliveryEngine\Application\Webhooks\WebhookStore;
use CetechDeliveryEngine\Application\Webhooks\WebhookSubscription;

/** Subscriptions and deliveries in arrays, with the same claim rule as the database store. */
final class InMemoryWebhookStore implements WebhookStore {

	/** @var array<int, WebhookSubscription> */
	public array $subscriptions = [];

	/** @var array<int, array<string, mixed>> */
	public array $deliveries = [];

	public function queue( int $subscription_id, string $event_id = 'evt_1' ): int {
		$id                      = count( $this->deliveries ) + 1;
		$this->deliveries[ $id ] = [
			'id'            => $id,
			'subscription'  => $subscription_id,
			'event_id'      => $event_id,
			'payload'       => '{"id":"' . $event_id . '"}',
			'state'         => self::PENDING,
			'attempts'      => 0,
			'next'          => 0,
			'lease'         => null,
			'response_code' => null,
			'error'         => null,
		];

		return $id;
	}

	public function add( string $label, string $url, array $event_types, string $site_hash, string $sealed_secret ): int {
		$id                         = count( $this->subscriptions ) + 1;
		$this->subscriptions[ $id ] = new WebhookSubscription( $id, $label, $url, $event_types, WebhookSubscription::ACTIVE, $site_hash, $sealed_secret );

		return $id;
	}

	public function find( int $id ): ?WebhookSubscription {
		return $this->subscriptions[ $id ] ?? null;
	}

	public function subscriptions(): array {
		return array_values( $this->subscriptions );
	}

	public function set_state( int $id, string $state ): void {
		$this->change( $id, [ 'state' => $state ] );
	}

	public function set_site( int $id, string $site_hash ): void {
		$this->change( $id, [ 'site_hash' => $site_hash ] );
	}

	public function set_secret( int $id, string $sealed_secret, ?string $previous_sealed, ?string $previous_until ): void {
		$this->change( $id, [ 'secret' => $sealed_secret, 'previous_secret' => $previous_sealed, 'previous_secret_until' => $previous_until ] );
	}

	/** @param array<string, mixed> $values */
	private function change( int $id, array $values ): void {
		$this->subscriptions[ $id ] = new WebhookSubscription( ...array_merge( get_object_vars( $this->subscriptions[ $id ] ), $values ) );
	}

	public function fan_out( int $limit ): int {
		return 0;
	}

	public function due( int $subscription_id, int $now, int $limit ): array {
		$due = array_filter( $this->deliveries, static fn ( array $row ): bool => $row['subscription'] === $subscription_id && self::PENDING === $row['state'] && $row['next'] <= $now );

		return array_slice( array_values( $due ), 0, $limit );
	}

	public function claim( int $delivery_id, int $now, int $lease_until ): ?string {
		$row = &$this->deliveries[ $delivery_id ];
		if ( self::PENDING !== $row['state'] || $row['next'] > $now ) {
			return null;
		}
		++$row['attempts'];
		$row['next']  = $lease_until;
		$row['lease'] = 'lease-' . $delivery_id . '-' . $row['attempts'];

		return $row['lease'];
	}

	public function mark_delivered( int $delivery_id, string $lease, int $response_code, int $now ): void {
		$this->finish( $delivery_id, $lease, [ 'state' => self::DELIVERED, 'response_code' => $response_code, 'error' => null ] );
	}

	public function mark_failed( int $delivery_id, string $lease, ?int $response_code, string $error, ?int $retry_at, int $now ): void {
		$this->finish( $delivery_id, $lease, [ 'state' => null === $retry_at ? self::DEAD : self::PENDING, 'response_code' => $response_code, 'error' => $error, 'next' => $retry_at ?? $now ] );
	}

	/** @param array<string, mixed> $values */
	private function finish( int $id, string $lease, array $values ): void {
		if ( $lease === $this->deliveries[ $id ]['lease'] ) {
			$this->deliveries[ $id ] = array_merge( $this->deliveries[ $id ], $values, [ 'lease' => null ] );
		}
	}

	public function requeue( int $delivery_id, int $now ): bool {
		return false;
	}

	public function deliveries( ?string $state, int $limit ): array {
		return [];
	}
}
