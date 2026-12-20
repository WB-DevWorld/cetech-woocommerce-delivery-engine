<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStorageException;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStore;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStoredRow;

/** One option row in memory, with the same compare-and-swap rule as the wpdb store. */
final class InMemoryEmergencyPauseStore implements EmergencyPauseStore {

	public ?string $value = null;
	public int $option_id = 41;
	public int $reads = 0;
	public int $writes = 0;
	public int $invalidations = 0;
	public bool $fail_reads = false;
	public bool $fail_writes = false;
	/** Runs once just before the next write, to stand in for a second administrator. */
	public ?\Closure $before_next_write = null;
	/** @var list<int> Open units of work, innermost last (see EmergencyPauseFixture). */
	public array $units = [];
	/** The unit that made the latest write, so a rollback undoes only its own write. */
	public ?int $last_write_unit = null;

	public function read(): ?EmergencyPauseStoredRow {
		++$this->reads;
		if ( $this->fail_reads ) {
			throw new EmergencyPauseStorageException();
		}

		return null === $this->value ? null : new EmergencyPauseStoredRow( $this->option_id, $this->value );
	}

	public function insert( string $value ): bool {
		$this->interleave();
		if ( null !== $this->value ) {
			return false;
		}
		++$this->writes;
		$this->value           = $value;
		$this->last_write_unit = [] === $this->units ? null : $this->units[ count( $this->units ) - 1 ];

		return true;
	}

	public function compare_and_swap( string $expected, string $value ): bool {
		$this->interleave();
		if ( $this->value !== $expected || $expected === $value ) {
			return false;
		}
		++$this->writes;
		$this->value           = $value;
		$this->last_write_unit = [] === $this->units ? null : $this->units[ count( $this->units ) - 1 ];

		return true;
	}

	public function invalidate(): void {
		++$this->invalidations;
	}

	/** Write directly, as another process would. */
	public function put( ?string $value ): void {
		$this->value = $value;
	}

	private function interleave(): void {
		if ( $this->fail_writes ) {
			throw new EmergencyPauseStorageException();
		}
		if ( null !== $this->before_next_write ) {
			$run                     = $this->before_next_write;
			$this->before_next_write = null;
			$run( $this );
		}
	}
}
