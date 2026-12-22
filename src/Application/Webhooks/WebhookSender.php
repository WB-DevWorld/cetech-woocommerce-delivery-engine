<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Webhooks;

use CetechDeliveryEngine\Support\Logger;

/**
 * Sends due deliveries: signed, at least once, retried with growing gaps for about three days, then
 * marked dead and logged.
 *
 * A receiver may get an event twice (for example when its answer was lost) or out of order. The
 * event id is the same on every attempt and `sequence` orders the events of one subject, so both
 * are safe to handle.
 */
final class WebhookSender {

	/** Wait after the 1st, 2nd, … failed attempt. One more failure after the last entry is final. */
	public const RETRY_DELAYS = [ 60, 300, 1800, 7200, 18000, 36000, 50400, 72000, 86400 ];

	public const MAX_RETRY_AFTER = 86400;
	public const BATCH_SIZE      = 20;
	public const BUDGET_SECONDS  = 25;

	/** Longer than one request can take, so a crashed worker's delivery becomes due again. */
	public const LEASE_SECONDS = 120;

	/** @var \Closure(): int */
	private \Closure $clock;

	/** @var \Closure(): string */
	private \Closure $site_hash;

	public function __construct(
		private readonly WebhookStore $store,
		private readonly WebhookTransport $transport,
		private readonly WebhookSecretBox $secrets,
		private readonly Logger $logger,
		callable $site_hash,
		?callable $clock = null
	) {
		$this->site_hash = \Closure::fromCallable( $site_hash );
		$this->clock     = null === $clock ? static fn (): int => time() : \Closure::fromCallable( $clock );
	}

	/** @return int Deliveries accepted by their receiver. */
	public function send_due(): int {
		$deadline = ( $this->clock )() + self::BUDGET_SECONDS;
		$site     = ( $this->site_hash )();
		$sent     = 0;
		foreach ( $this->store->subscriptions() as $subscription ) {
			// A copy of the shop at another address must not send to the real receivers.
			if ( WebhookSubscription::ACTIVE !== $subscription->state || ! hash_equals( $subscription->site_hash, $site ) ) {
				continue;
			}
			$sent += $this->send_for( $subscription, $deadline );
		}

		return $sent;
	}

	private function send_for( WebhookSubscription $subscription, int $deadline ): int {
		$secrets = $this->usable_secrets( $subscription );
		if ( [] === $secrets ) {
			$this->logger->error( 'A webhook has no readable signing secret and is not sending. Rotate its secret.', [ 'webhook_id' => $subscription->id ] );

			return 0;
		}
		$sent = 0;
		foreach ( $this->store->due( $subscription->id, ( $this->clock )(), self::BATCH_SIZE ) as $delivery ) {
			$now = ( $this->clock )();
			if ( $now >= $deadline ) {
				break;
			}
			$lease = $this->store->claim( $delivery['id'], $now, $now + self::LEASE_SECONDS );
			if ( null === $lease ) {
				continue;
			}
			$attempt = $delivery['attempts'] + 1;
			if ( $attempt > count( self::RETRY_DELAYS ) + 1 ) {
				// The final attempt never reported back.
				$this->give_up( $subscription, $delivery['id'], $lease, null, 'no_outcome' );
				continue;
			}
			$response = $this->transport->post( $subscription->url, WebhookSignature::headers( $delivery['event_id'], $now, $delivery['payload'], $secrets ), $delivery['payload'] );
			if ( $response->accepted() ) {
				$this->store->mark_delivered( $delivery['id'], $lease, (int) $response->code, ( $this->clock )() );
				++$sent;
				continue;
			}
			$this->failed( $subscription, $delivery['id'], $lease, $attempt, $response );
			// The receiver is in trouble: leave its other deliveries for a later run.
			break;
		}

		return $sent;
	}

	private function failed( WebhookSubscription $subscription, int $delivery_id, string $lease, int $attempt, WebhookResponse $response ): void {
		$error = null === $response->code ? 'no_answer' : 'http_' . $response->code;
		if ( 410 === $response->code ) {
			$this->give_up( $subscription, $delivery_id, $lease, 410, $error );
			$this->store->set_state( $subscription->id, WebhookSubscription::DISABLED );

			return;
		}
		$delay = self::RETRY_DELAYS[ $attempt - 1 ] ?? null;
		if ( null === $delay ) {
			$this->give_up( $subscription, $delivery_id, $lease, $response->code, $error );

			return;
		}
		$delay = max( $delay + random_int( 0, intdiv( $delay, 10 ) ), min( self::MAX_RETRY_AFTER, $response->retry_after ?? 0 ) );
		$now   = ( $this->clock )();
		$this->store->mark_failed( $delivery_id, $lease, $response->code, $error, $now + $delay, $now );
	}

	private function give_up( WebhookSubscription $subscription, int $delivery_id, string $lease, ?int $code, string $error ): void {
		$this->store->mark_failed( $delivery_id, $lease, $code, $error, null, ( $this->clock )() );
		$this->logger->error( 'A webhook delivery was given up on.', [ 'webhook_id' => $subscription->id, 'delivery_id' => $delivery_id, 'error' => $error ] );
	}

	/**
	 * @return list<string>
	 */
	private function usable_secrets( WebhookSubscription $subscription ): array {
		$current = $this->secrets->open( $subscription->secret );
		if ( null === $current ) {
			return [];
		}
		$previous = null !== $subscription->previous_secret && (string) $subscription->previous_secret_until > gmdate( 'Y-m-d H:i:s', ( $this->clock )() )
			? $this->secrets->open( $subscription->previous_secret )
			: null;

		return null === $previous ? [ $current ] : [ $current, $previous ];
	}
}
