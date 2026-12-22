<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Webhooks;

use CetechDeliveryEngine\Domain\Events\DomainEventType;

/** Staff actions on webhooks. Refusals are `InvalidArgumentException` with a message for staff. */
final class WebhookSubscriptionService {

	/** The old secret keeps signing for this long after a rotation, so a receiver can switch over. */
	public const ROTATION_OVERLAP_SECONDS = 86400;

	/** @var \Closure(string): bool */
	private \Closure $url_allowed;

	/** @var \Closure(): string */
	private \Closure $site_hash;

	/** @var \Closure(): int */
	private \Closure $clock;

	/**
	 * @param callable(string): bool $url_allowed Whether WordPress may send to the address.
	 * @param callable(): string     $site_hash
	 */
	public function __construct(
		private readonly WebhookStore $store,
		private readonly WebhookSecretBox $secrets,
		callable $url_allowed,
		callable $site_hash,
		?callable $clock = null
	) {
		$this->url_allowed = \Closure::fromCallable( $url_allowed );
		$this->site_hash   = \Closure::fromCallable( $site_hash );
		$this->clock       = null === $clock ? static fn (): int => time() : \Closure::fromCallable( $clock );
	}

	/**
	 * @param list<string> $event_types Empty means every type.
	 *
	 * @return array{id: int, secret: string} The secret is shown this once.
	 */
	public function add( string $label, string $url, array $event_types ): array {
		$label = trim( $label );
		if ( '' === $label || strlen( $label ) > 191 ) {
			throw new \InvalidArgumentException( 'Give the webhook a name of at most 191 characters.' );
		}
		if ( strlen( $url ) > 500 || ! ( $this->url_allowed )( $url ) ) {
			throw new \InvalidArgumentException( 'Use a public https:// address of at most 500 characters.' );
		}
		$unknown = array_diff( $event_types, DomainEventType::values() );
		if ( [] !== $unknown ) {
			throw new \InvalidArgumentException( 'Unknown event type: ' . implode( ', ', $unknown ) );
		}
		$secret = WebhookSignature::new_secret();

		return [
			'id'     => $this->store->add( $label, $url, array_values( array_unique( $event_types ) ), ( $this->site_hash )(), $this->secrets->seal( $secret ) ),
			'secret' => $secret,
		];
	}

	public function pause( int $id ): void {
		$this->usable( $id );
		$this->store->set_state( $id, WebhookSubscription::PAUSED );
	}

	public function resume( int $id ): void {
		$this->usable( $id );
		$this->store->set_state( $id, WebhookSubscription::ACTIVE );
	}

	public function disable( int $id ): void {
		$this->usable( $id );
		$this->store->set_state( $id, WebhookSubscription::DISABLED );
	}

	/** Confirms that this site, at its current address, is the one that should send. */
	public function confirm_site( int $id ): void {
		$this->usable( $id );
		$this->store->set_site( $id, ( $this->site_hash )() );
	}

	/** @return string The new secret, shown this once. */
	public function rotate_secret( int $id ): string {
		$subscription = $this->usable( $id );
		$secret       = WebhookSignature::new_secret();
		$this->store->set_secret( $id, $this->secrets->seal( $secret ), $subscription->secret, gmdate( 'Y-m-d H:i:s', ( $this->clock )() + self::ROTATION_OVERLAP_SECONDS ) );

		return $secret;
	}

	/** Whether the webhook was set up on this site address, and so may send from it. */
	public function belongs_here( WebhookSubscription $subscription ): bool {
		return hash_equals( $subscription->site_hash, ( $this->site_hash )() );
	}

	private function usable( int $id ): WebhookSubscription {
		$subscription = $this->store->find( $id );
		if ( null === $subscription ) {
			throw new \InvalidArgumentException( 'There is no webhook with that id.' );
		}
		if ( WebhookSubscription::DISABLED === $subscription->state ) {
			throw new \InvalidArgumentException( 'That webhook is disabled for good. Add a new one instead.' );
		}

		return $subscription;
	}
}
