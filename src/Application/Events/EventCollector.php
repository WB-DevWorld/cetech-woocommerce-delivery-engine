<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Events;

/**
 * Copies new rows of the source logs into the outbox.
 *
 * A database hands out row ids before a transaction commits, so row 11 can become visible before
 * row 10. The cursor therefore moves only past rows older than SETTLE_SECONDS; younger rows are
 * read again on the next run and recognised by their source key.
 *
 * The first run records nothing: it starts at the end of each log, so switching events on never
 * sends the shop's history.
 */
final class EventCollector {

	public const SETTLE_SECONDS = 300;
	public const PAGE_SIZE      = 200;
	public const MAX_PAGES      = 10;

	/** @var \Closure(): int */
	private \Closure $clock;

	/**
	 * @param list<EventSource> $sources
	 */
	public function __construct(
		private readonly array $sources,
		private readonly EventOutbox $outbox,
		private readonly EventCursorStore $cursors,
		?callable $clock = null
	) {
		$this->clock = null === $clock ? static fn (): int => time() : \Closure::fromCallable( $clock );
	}

	/** @return int The number of events added. */
	public function collect(): int {
		$added = 0;
		foreach ( $this->sources as $source ) {
			$cursor = $this->cursors->get( $source->name() );
			if ( null === $cursor ) {
				$this->cursors->set( $source->name(), $source->latest_id() );
				continue;
			}
			$added += $this->collect_source( $source, $cursor );
		}

		return $added;
	}

	private function collect_source( EventSource $source, int $cursor ): int {
		$settled_before = gmdate( 'Y-m-d H:i:s', ( $this->clock )() - self::SETTLE_SECONDS );
		$position       = $cursor;
		$settled        = $cursor;
		$settling       = true;
		$added          = 0;

		for ( $page = 0; $page < self::MAX_PAGES; ++$page ) {
			$rows = $source->rows_after( $position, self::PAGE_SIZE );
			if ( [] === $rows ) {
				break;
			}
			$keys     = array_map( static fn ( array $row ): string => self::source_key( $source->name(), (int) $row['id'] ), $rows );
			$recorded = array_fill_keys( $this->outbox->recorded( $keys ), true );
			foreach ( $rows as $index => $row ) {
				if ( ! isset( $recorded[ $keys[ $index ] ] ) ) {
					try {
						$event = $source->event( $row );
					} catch ( \InvalidArgumentException ) {
						// A damaged old row has no event; it must not hold up the rows after it.
						$event = null;
					}
					if ( null !== $event && $this->outbox->record( $event ) ) {
						++$added;
					}
				}
				$position = (int) $row['id'];
				$settling = $settling && (string) $row['created_at'] < $settled_before;
				if ( $settling ) {
					$settled = $position;
				}
			}
			if ( $settled > $cursor ) {
				$this->cursors->set( $source->name(), $settled );
			}
			if ( count( $rows ) < self::PAGE_SIZE ) {
				break;
			}
		}

		return $added;
	}

	public static function source_key( string $source, int $id ): string {
		return $source . ':' . $id;
	}
}
