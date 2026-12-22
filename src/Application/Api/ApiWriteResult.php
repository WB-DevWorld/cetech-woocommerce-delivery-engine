<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api;

/**
 * The accepted answer of a write: the HTTP status and the public body. This is what a repeated
 * request with the same idempotency key gets back.
 */
final class ApiWriteResult {

	/**
	 * @param array<string, mixed> $body
	 */
	public function __construct(
		public readonly int $status,
		public readonly array $body,
		public readonly bool $replayed = false
	) {
	}
}
