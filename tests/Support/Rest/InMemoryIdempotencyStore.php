<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

use CetechDeliveryEngine\Application\Api\Idempotency\IdempotencyStore;

final class InMemoryIdempotencyStore implements IdempotencyStore {

	/** @var array<string, string> */
	public array $records = [];

	public bool $fails = false;

	public function claim( string $name, string $value ): bool {
		$this->check();
		if ( isset( $this->records[ $name ] ) ) {
			return false;
		}
		$this->records[ $name ] = $value;

		return true;
	}

	public function read( string $name ): ?string {
		$this->check();

		return $this->records[ $name ] ?? null;
	}

	public function swap( string $name, string $expected, string $value ): bool {
		$this->check();
		if ( ( $this->records[ $name ] ?? null ) !== $expected ) {
			return false;
		}
		$this->records[ $name ] = $value;

		return true;
	}

	public function release( string $name, string $expected ): void {
		$this->check();
		if ( ( $this->records[ $name ] ?? null ) === $expected ) {
			unset( $this->records[ $name ] );
		}
	}

	public function purge( string $before, int $limit ): void {
		$this->check();
		$this->records = array_filter( $this->records, static fn ( string $value ): bool => $value >= $before );
	}

	private function check(): void {
		if ( $this->fails ) {
			throw new \RuntimeException( 'Storage is down.' );
		}
	}
}
