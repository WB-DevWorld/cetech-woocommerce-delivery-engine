<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Webhooks;

/** One receiver. Secrets are held encrypted (WebhookSecretBox). */
final class WebhookSubscription {

	public const ACTIVE   = 'active';
	/** Events queue up and are sent after a resume. */
	public const PAUSED   = 'paused';
	/** Final: no new events are queued and nothing is sent. */
	public const DISABLED = 'disabled';

	/**
	 * @param list<string> $event_types Empty means every type.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $label,
		public readonly string $url,
		public readonly array $event_types,
		public readonly string $state,
		public readonly string $site_hash,
		public readonly string $secret,
		public readonly ?string $previous_secret = null,
		public readonly ?string $previous_secret_until = null
	) {
	}

	public function wants( string $event_type ): bool {
		return self::DISABLED !== $this->state && ( [] === $this->event_types || in_array( $event_type, $this->event_types, true ) );
	}
}
