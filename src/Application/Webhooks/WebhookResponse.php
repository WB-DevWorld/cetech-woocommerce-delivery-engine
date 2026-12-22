<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Webhooks;

/** What came back. The body is never kept. A null code means there was no HTTP answer. */
final class WebhookResponse {

	public function __construct( public readonly ?int $code, public readonly ?int $retry_after = null ) {
	}

	public function accepted(): bool {
		return null !== $this->code && $this->code >= 200 && $this->code < 300;
	}
}
