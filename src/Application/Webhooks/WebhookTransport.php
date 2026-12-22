<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Webhooks;

interface WebhookTransport {

	public const TIMEOUT_SECONDS = 10;

	/**
	 * One POST, without following redirects.
	 *
	 * @param array<string, string> $headers
	 */
	public function post( string $url, array $headers, string $body ): WebhookResponse;
}
