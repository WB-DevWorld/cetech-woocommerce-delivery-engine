<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Events;

use CetechDeliveryEngine\Application\Events\EventCollector;
use CetechDeliveryEngine\Tests\Support\Events\InMemoryEventLog;
use PHPUnit\Framework\TestCase;

final class EventCollectorTest extends TestCase {

	private const NOW = 1_800_000_000;

	private InMemoryEventLog $log;

	private int $now = self::NOW;

	protected function setUp(): void {
		parent::setUp();
		$this->log = new InMemoryEventLog();
	}

	public function test_the_first_run_starts_at_the_end_and_sends_no_history(): void {
		$this->rows( [ 1, 2, 3 ], 9000 );

		self::assertSame( 0, $this->collect() );
		self::assertSame( [], $this->log->events );
		self::assertSame( 3, $this->log->cursor );

		$this->rows( [ 4 ], 0 );
		self::assertSame( 1, $this->collect() );
		self::assertSame( [ 'log:4' ], array_keys( $this->log->events ) );
	}

	public function test_a_row_that_becomes_visible_late_is_still_recorded_once(): void {
		$this->log->cursor = 0;
		$this->rows( [ 11 ], 5 );
		self::assertSame( 1, $this->collect() );
		self::assertSame( 0, $this->log->cursor, 'A young row does not move the cursor.' );

		$this->rows( [ 10 ], 6 );
		self::assertSame( 1, $this->collect() );
		self::assertSame( 0, $this->collect(), 'Rows read again are recognised.' );
		self::assertSame( [ 'log:11', 'log:10' ], array_keys( $this->log->events ) );

		$this->now += EventCollector::SETTLE_SECONDS + 60;
		self::assertSame( 0, $this->collect() );
		self::assertSame( 11, $this->log->cursor );
	}

	public function test_the_cursor_stops_before_the_first_young_row(): void {
		$this->log->cursor = 0;
		$this->rows( [ 1, 3 ], 9000 );
		$this->rows( [ 2 ], 1 );

		self::assertSame( 3, $this->collect() );
		self::assertSame( 1, $this->log->cursor );
	}

	public function test_many_rows_are_read_in_pages_and_the_rest_next_time(): void {
		$this->log->cursor = 0;
		$total             = EventCollector::PAGE_SIZE * EventCollector::MAX_PAGES + 7;
		$this->rows( range( 1, $total ), 9000 );

		self::assertSame( $total - 7, $this->collect() );
		self::assertSame( 7, $this->collect() );
		self::assertCount( $total, $this->log->events );
	}

	public function test_a_damaged_row_does_not_hold_up_the_rows_after_it(): void {
		$this->log->cursor  = 0;
		$this->log->damaged = [ 1 ];
		$this->rows( [ 1, 2 ], 9000 );

		self::assertSame( 1, $this->collect() );
		self::assertSame( 2, $this->log->cursor );
	}

	public function test_a_storage_failure_leaves_the_cursor_so_nothing_is_lost(): void {
		$this->log->cursor      = 0;
		$this->log->fail_writes = true;
		$this->rows( [ 1 ], 9000 );
		try {
			$this->collect();
			self::fail( 'The failure must surface.' );
		} catch ( \RuntimeException ) {
			self::assertSame( 0, $this->log->cursor );
		}

		$this->log->fail_writes = false;
		self::assertSame( 1, $this->collect() );
	}

	/** @param list<int> $ids */
	private function rows( array $ids, int $age ): void {
		foreach ( $ids as $id ) {
			$this->log->rows[ $id ] = gmdate( 'Y-m-d H:i:s', $this->now - $age );
		}
	}

	private function collect(): int {
		return ( new EventCollector( [ $this->log ], $this->log, $this->log, fn (): int => $this->now ) )->collect();
	}
}
