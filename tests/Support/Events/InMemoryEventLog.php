<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Events;

use CetechDeliveryEngine\Application\Events\EventCursorStore;
use CetechDeliveryEngine\Application\Events\EventOutbox;
use CetechDeliveryEngine\Application\Events\EventSource;
use CetechDeliveryEngine\Domain\Events\DomainEvent;
use CetechDeliveryEngine\Domain\Events\DomainEventType;

/** A source log, its cursor and the outbox, held in arrays. */
final class InMemoryEventLog implements EventCursorStore, EventOutbox, EventSource {

	/** @var array<int, string> Row id => created_at. */
	public array $rows = [];

	/** @var list<int> Rows whose stored values are damaged. */
	public array $damaged = [];

	public ?int $cursor = null;

	/** @var array<string, DomainEvent> */
	public array $events = [];

	public bool $fail_writes = false;

	public function name(): string {
		return 'log';
	}

	public function latest_id(): int {
		return [] === $this->rows ? 0 : max( array_keys( $this->rows ) );
	}

	public function rows_after( int $after_id, int $limit ): array {
		ksort( $this->rows );
		$rows = [];
		foreach ( $this->rows as $id => $created_at ) {
			if ( $id > $after_id && count( $rows ) < $limit ) {
				$rows[] = [ 'id' => (string) $id, 'created_at' => $created_at ];
			}
		}

		return $rows;
	}

	public function event( array $row ): ?DomainEvent {
		if ( in_array( (int) $row['id'], $this->damaged, true ) ) {
			throw new \InvalidArgumentException( 'damaged' );
		}

		return new DomainEvent( DomainEventType::ConfigurationChanged, 'log:' . $row['id'], 'configuration:delivery_areas', (int) $row['id'], $row['created_at'], [ 'area' => 'delivery_areas' ] );
	}

	public function get( string $source ): ?int {
		return $this->cursor;
	}

	public function set( string $source, int $id ): void {
		$this->cursor = $id;
	}

	public function recorded( array $source_keys ): array {
		return array_values( array_intersect( $source_keys, array_keys( $this->events ) ) );
	}

	public function record( DomainEvent $event ): bool {
		if ( $this->fail_writes ) {
			throw new \RuntimeException( 'storage' );
		}
		if ( isset( $this->events[ $event->source_key ] ) ) {
			return false;
		}
		$this->events[ $event->source_key ] = $event;

		return true;
	}
}
