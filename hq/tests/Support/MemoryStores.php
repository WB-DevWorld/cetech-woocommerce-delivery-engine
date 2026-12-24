<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Tests\Support;

use CetechDeliveryHq\Api\Client;
use CetechDeliveryHq\Rules\RuleSet;
use CetechDeliveryHq\Store\ClientStore;
use CetechDeliveryHq\Store\MasterStore;
use CetechDeliveryHq\Store\QuoteStore;
use CetechDeliveryHq\Store\RecordStore;
use CetechDeliveryHq\Store\RuleSetStore;

/** Every HQ store in memory, for tests. */
final class MemoryStores implements ClientStore, MasterStore, QuoteStore, RecordStore, RuleSetStore {

	/** @var array<string, array<string, mixed>> */
	public array $masters = [];

	/** @var array<string, array<string, mixed>> */
	public array $quotes = [];

	/** @var array<string, array<string, mixed>> */
	public array $records = [];

	/** @var array<string, array<string, array<string, mixed>>> */
	public array $events = [];

	/** @var array<string, Client> */
	public array $clients = [];

	public ?RuleSet $rules = null;

	/** Runs once just before an insert, to play the request that got there first. */
	public ?\Closure $before_insert = null;

	public function find_by_key_hash( string $key_hash ): ?Client {
		return $this->clients[ $key_hash ] ?? null;
	}

	public function current(): ?RuleSet {
		return $this->rules;
	}

	public function whole_set( string $kind ): ?array {
		return $this->masters[ $kind ] ?? null;
	}

	public function replace( string $kind, array $set ): void {
		$this->masters[ $kind ] = $set;
	}

	public function item( string $kind, string $key ): ?array {
		return $this->masters[ $kind ]['items'][ $key ] ?? null;
	}

	public function save( string $quote_id, array $entry ): void {
		$this->quotes[ $quote_id ] = $entry;
	}

	public function find( string $id ): ?array {
		return $this->quotes[ $id ] ?? $this->records[ $id ] ?? null;
	}

	public function insert( array $record ): bool {
		if ( null !== $this->before_insert ) {
			$first               = $this->before_insert;
			$this->before_insert = null;
			$first();
		}
		if ( null !== $this->find_by_order( $record['channel'], $record['store_order_id'] ) || null !== $this->find_by_quote( $record['quote_id'] ) ) {
			return false;
		}
		$this->records[ $record['record_id'] ] = $record;

		return true;
	}

	public function find_by_order( string $channel, string $store_order_id ): ?array {
		foreach ( $this->records as $record ) {
			if ( $record['channel'] === $channel && $record['store_order_id'] === $store_order_id ) {
				return $record;
			}
		}

		return null;
	}

	public function find_by_quote( string $quote_id ): ?array {
		foreach ( $this->records as $record ) {
			if ( $record['quote_id'] === $quote_id ) {
				return $record;
			}
		}

		return null;
	}

	public function add_event( string $record_id, array $event ): bool {
		if ( isset( $this->events[ $record_id ][ $event['event_id'] ] ) ) {
			return false;
		}
		$this->events[ $record_id ][ $event['event_id'] ] = $event;

		return true;
	}

	public function events( string $record_id ): array {
		return array_values( $this->events[ $record_id ] ?? [] );
	}
}
