<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Api;

final class Response {

	/**
	 * @param array<string, mixed>|null $body    Null for an answer without a body.
	 * @param array<string, string>     $headers
	 */
	public function __construct( public readonly int $status, public readonly ?array $body, public readonly array $headers = [] ) {
	}
}
