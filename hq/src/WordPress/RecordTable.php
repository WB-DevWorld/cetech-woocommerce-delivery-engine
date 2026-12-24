<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

use CetechDeliveryHq\Store\RecordStore;

final class RecordTable implements RecordStore {

	public function __construct( private readonly Database $database ) {
	}

	public function insert( array $record ): bool {
		$this->database->run(
			'INSERT INTO ' . $this->records() . ' (record_id, channel, store_order_id, quote_id, record) VALUES (%s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE record_id = record_id',
			$record['record_id'],
			$record['channel'],
			$record['store_order_id'],
			$record['quote_id'],
			Database::pack( $record )
		);

		// Ask instead of counting changed rows: the count depends on how the connection is set up.
		return null !== $this->find( $record['record_id'] );
	}

	public function find( string $record_id ): ?array {
		return $this->one( 'record_id = %s', $record_id );
	}

	public function find_by_order( string $channel, string $store_order_id ): ?array {
		return $this->one( 'channel = %s AND store_order_id = %s', $channel, $store_order_id );
	}

	public function find_by_quote( string $quote_id ): ?array {
		return $this->one( 'quote_id = %s', $quote_id );
	}

	public function add_event( string $record_id, array $event ): bool {
		return $this->database->transaction(
			function () use ( $record_id, $event ): bool {
				// Holding the record's row makes two posts of one event wait for each other.
				$this->database->rows( 'SELECT record_id FROM ' . $this->records() . ' WHERE record_id = %s FOR UPDATE', $record_id );
				if ( [] !== $this->database->rows( 'SELECT id FROM ' . $this->events_table() . ' WHERE record_id = %s AND event_id = %s', $record_id, $event['event_id'] ) ) {
					return false;
				}
				$this->database->run( 'INSERT INTO ' . $this->events_table() . ' (record_id, event_id, event) VALUES (%s, %s, %s)', $record_id, $event['event_id'], Database::pack( $event ) );

				return true;
			}
		);
	}

	public function events( string $record_id ): array {
		return array_map( static fn ( array $row ): array => Database::unpack( $row['event'] ), $this->database->rows( 'SELECT event FROM ' . $this->events_table() . ' WHERE record_id = %s ORDER BY id', $record_id ) );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function one( string $where, string ...$values ): ?array {
		$row = $this->database->rows( 'SELECT record FROM ' . $this->records() . ' WHERE ' . $where, ...$values )[0] ?? null;

		return null === $row ? null : Database::unpack( $row['record'] );
	}

	private function records(): string {
		return $this->database->table( 'records' );
	}

	private function events_table(): string {
		return $this->database->table( 'events' );
	}
}
