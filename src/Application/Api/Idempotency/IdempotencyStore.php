<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\Idempotency;

/**
 * Storage of idempotency records. Values are opaque ASCII strings that start with a fixed-width
 * expiry time, so expired records can be found without decoding them.
 *
 * Every method throws \RuntimeException when the storage cannot answer.
 */
interface IdempotencyStore {

	/** Writes the first record under this name. Exactly one concurrent caller gets true. */
	public function claim( string $name, string $value ): bool;

	public function read( string $name ): ?string;

	/** Replaces the record only while it still holds $expected. */
	public function swap( string $name, string $expected, string $value ): bool;

	/** Removes the record only while it still holds $expected. */
	public function release( string $name, string $expected ): void;

	/** Removes a bounded number of records whose value sorts before $before. */
	public function purge( string $before, int $limit ): void;
}
