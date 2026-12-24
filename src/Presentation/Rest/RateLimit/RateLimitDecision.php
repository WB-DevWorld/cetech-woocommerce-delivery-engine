<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\RateLimit;

final class RateLimitDecision {

	public function __construct(
		public readonly bool $allowed,
		public readonly int $remaining,
		public readonly int $retry_after
	) {
	}
}
