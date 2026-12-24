<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Store;

interface RecordStore {

	/**
	 * Keep a new record. The store must hold one record for each order and one for each quote, even
	 * when two requests arrive together.
	 *
	 * @param array<string, mixed> $record
	 *
	 * @return bool False when the order or the quote already has a record; nothing is written then.
	 */
	public function insert( array $record ): bool;

	/**
	 * @return array<string, mixed>|null
	 */
	public function find( string $record_id ): ?array;

	/**
	 * @return array<string, mixed>|null
	 */
	public function find_by_order( string $channel, string $store_order_id ): ?array;

	/**
	 * @return array<string, mixed>|null
	 */
	public function find_by_quote( string $quote_id ): ?array;

	/**
	 * Keep one event of a record. Events are only ever added.
	 *
	 * @param array<string, mixed> $event
	 *
	 * @return bool False when the record already has an event with this event_id.
	 */
	public function add_event( string $record_id, array $event ): bool;

	/**
	 * @return list<array<string, mixed>> In the order they were received.
	 */
	public function events( string $record_id ): array;
}
