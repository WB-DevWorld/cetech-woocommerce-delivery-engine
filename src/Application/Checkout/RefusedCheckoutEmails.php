<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Checkout;

use CetechDeliveryEngine\Application\Shipment\AttentionIndexBusyException;
use CetechDeliveryEngine\Application\Shipment\AttentionIndexLock;
use CetechDeliveryEngine\Infrastructure\WordPress\ActionSchedulerReadiness;
use CetechDeliveryEngine\Support\Logger;

/**
 * Tells staff by email that checkout refuses customers.
 *
 * It adds no list of its own: CheckoutRefusalAlerts says what happened, and what staff marked as
 * checked is not sent. The shopper's request only plans a background task; the email leaves from there,
 * so a slow or broken mail server can't hold up or change a checkout.
 */
final class RefusedCheckoutEmails {

	public const HOOK  = 'cetech_de_refused_checkout_email';
	public const GROUP = 'cetech-delivery-engine-refused-checkouts';

	/** When each reason was last sent, failed tries, and the last email. No address is kept here. */
	public const STATE = 'cetech_de_refused_checkout_email_state';

	/** At most one email in this time about the same reason. */
	public const QUIET_SECONDS = 3600;

	/** Staff paused checkout themselves, so they only need a reminder. */
	public const QUIET_SECONDS_PAUSED = 86400;

	public const RETRY_SECONDS = 600;

	public const MAX_TRIES = 3;

	public function __construct(
		private readonly CheckoutRefusalAlerts $alerts = new CheckoutRefusalAlerts(),
		private readonly RefusedCheckoutReceivers $receivers = new RefusedCheckoutReceivers(),
		private readonly Logger $logger = new Logger()
	) {
	}

	public static function clear(): void {
		ActionSchedulerReadiness::unschedule_all( self::HOOK, self::GROUP );
	}

	/** Runs while the shopper waits, so it only plans the email. CheckoutRefusalAlerts catches what goes wrong. */
	public function plan( mixed $reason = '' ): void {
		if ( ! is_string( $reason ) || [] === $this->receivers->all() ) {
			return;
		}

		// Within the quiet time the email waits for its end, so that later refusals are still reported once.
		self::plan_at( max( time(), self::quiet_until( $reason, self::state() ) ) );
	}

	/** The background task. */
	public function send(): void {
		$receivers = $this->receivers->all();

		if ( [] === $receivers ) {
			return;
		}

		$alerts = $this->alerts->all();
		$before = [];
		$due    = [];

		try {
			// Written down before sending: of two tasks at once, only one finds something to send.
			self::change(
				static function ( array $state ) use ( $alerts, &$before, &$due ): array {
					$before = $state['reasons'];
					$due    = self::due( $alerts, $state );

					foreach ( $due as $reason => $alert ) {
						$state['reasons'][ $reason ] = [ 'sent_at' => time(), 'last_at' => $alert['last_at'], 'reference' => $alert['reference'] ];
					}

					return $state;
				}
			);
		} catch ( \Throwable ) {
			self::plan_at( time() + self::RETRY_SECONDS );

			return;
		}

		if ( [] === $due ) {
			return;
		}

		[ $subject, $body ] = RefusedCheckoutEmailText::about( $due );

		$sent  = $this->deliver( $receivers, $subject, $body );
		$again = false;

		self::change(
			static function ( array $state ) use ( $before, $due, $sent, $receivers, $subject, $body, &$again ): array {
				$state['last']  = self::record_of( false, $sent, count( $receivers ), $subject, $body );
				$state['tries'] = $sent > 0 ? 0 : $state['tries'] + 1;

				if ( 0 === $sent ) {
					// Nobody was told, so these reasons count as not sent.
					$state['reasons'] = array_diff_key( $state['reasons'], $due ) + array_intersect_key( $before, $due );
					$again            = $state['tries'] < self::MAX_TRIES;

					// The next refusal starts a new round of tries.
					$state['tries'] = $again ? $state['tries'] : 0;
				}

				return $state;
			}
		);

		if ( $sent < count( $receivers ) ) {
			$this->logger->error( 'WordPress could not send the email about refused checkouts to every address.', [ 'sent' => $sent, 'receivers' => count( $receivers ) ] );
		}

		if ( $again ) {
			self::plan_at( time() + self::RETRY_SECONDS );
		}
	}

	/** @return array{sent: int, of: int} How many addresses WordPress sent the test to. */
	public function send_test(): array {
		$receivers = $this->receivers->all();

		if ( [] === $receivers ) {
			return [ 'sent' => 0, 'of' => 0 ];
		}

		[ $subject, $body ] = RefusedCheckoutEmailText::test();

		$sent = $this->deliver( $receivers, $subject, $body );

		try {
			self::change(
				static function ( array $state ) use ( $sent, $receivers, $subject, $body ): array {
					$state['last'] = self::record_of( true, $sent, count( $receivers ), $subject, $body );

					return $state;
				}
			);
		} catch ( AttentionIndexBusyException ) {
			$this->logger->info( 'The test email was sent, but not kept to read in Settings.' );
		}

		return [ 'sent' => $sent, 'of' => count( $receivers ) ];
	}

	/** @return array{at: int, test: bool, sent: int, of: int, subject: string, body: string}|null */
	public function last(): ?array {
		return self::state()['last'];
	}

	/**
	 * One email for each address: one wrong address does not stop the others, and nobody sees the rest.
	 *
	 * @param list<string> $receivers
	 */
	private function deliver( array $receivers, string $subject, string $body ): int {
		$sent = 0;

		foreach ( $receivers as $receiver ) {
			try {
				$sent += wp_mail( $receiver, $subject, $body ) ? 1 : 0;
			} catch ( \Throwable $error ) {
				// Without the message, because mail plugins put the address in it.
				$this->logger->error( 'Sending the email about refused checkouts stopped with an error.', [ 'error' => $error::class ] );
			}
		}

		return $sent;
	}

	/**
	 * What staff have not been told yet and may be told now.
	 *
	 * @param array<string, array{count: int, first_at: int, last_at: int, reference: string}> $alerts
	 * @param array{reasons: array<string, array{sent_at: int, last_at: int, reference: string}>, tries: int, last: array{at: int, test: bool, sent: int, of: int, subject: string, body: string}|null} $state
	 *
	 * @return array<string, array{count: int, first_at: int, last_at: int, reference: string}>
	 */
	private static function due( array $alerts, array $state ): array {
		return array_filter(
			$alerts,
			static function ( array $alert, string $reason ) use ( $state ): bool {
				$told = $state['reasons'][ $reason ] ?? null;
				$new  = null === $told || $told['last_at'] !== $alert['last_at'] || $told['reference'] !== $alert['reference'];

				return $new && self::quiet_until( $reason, $state ) <= time();
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/** @param array{reasons: array<string, array{sent_at: int, last_at: int, reference: string}>, tries: int, last: array{at: int, test: bool, sent: int, of: int, subject: string, body: string}|null} $state */
	private static function quiet_until( string $reason, array $state ): int {
		$sent_at = $state['reasons'][ $reason ]['sent_at'] ?? 0;

		// A clock that was set back must not silence a reason for longer than its quiet time.
		return 0 === $sent_at || $sent_at > time() ? 0 : $sent_at + ( 'checkout_suspended' === $reason ? self::QUIET_SECONDS_PAUSED : self::QUIET_SECONDS );
	}

	/** One waiting task is enough, unless it comes later than this one should. */
	private static function plan_at( int $at ): void {
		if ( ! ActionSchedulerReadiness::can_schedule_single() || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}

		// Not Action Scheduler's own "unique": it also counts the task that is running, which may have read the list already.
		$waiting = as_get_scheduled_actions(
			[ 'hook' => self::HOOK, 'group' => self::GROUP, 'status' => 'pending', 'date' => '@' . $at, 'date_compare' => '<=', 'per_page' => 1 ],
			'ids'
		);

		if ( [] === $waiting ) {
			as_schedule_single_action( $at, self::HOOK, [], self::GROUP );
		}
	}

	/** @return array{at: int, test: bool, sent: int, of: int, subject: string, body: string} */
	private static function record_of( bool $test, int $sent, int $of, string $subject, string $body ): array {
		return [ 'at' => time(), 'test' => $test, 'sent' => $sent, 'of' => $of, 'subject' => $subject, 'body' => $body ];
	}

	/** @return array{reasons: array<string, array{sent_at: int, last_at: int, reference: string}>, tries: int, last: array{at: int, test: bool, sent: int, of: int, subject: string, body: string}|null} */
	private static function state(): array {
		$stored  = get_option( self::STATE, [] );
		$stored  = is_array( $stored ) ? $stored : [];
		$reasons = [];

		foreach ( CheckoutRefusalAlerts::REASONS as $reason ) {
			$entry = $stored['reasons'][ $reason ] ?? null;

			if ( is_array( $entry ) ) {
				$reasons[ $reason ] = [ 'sent_at' => (int) ( $entry['sent_at'] ?? 0 ), 'last_at' => (int) ( $entry['last_at'] ?? 0 ), 'reference' => (string) ( $entry['reference'] ?? '' ) ];
			}
		}

		$last = $stored['last'] ?? null;

		return [
			'reasons' => $reasons,
			'tries'   => (int) ( $stored['tries'] ?? 0 ),
			'last'    => is_array( $last ) ? [
				'at'      => (int) ( $last['at'] ?? 0 ),
				'test'    => (bool) ( $last['test'] ?? false ),
				'sent'    => (int) ( $last['sent'] ?? 0 ),
				'of'      => (int) ( $last['of'] ?? 0 ),
				'subject' => (string) ( $last['subject'] ?? '' ),
				'body'    => (string) ( $last['body'] ?? '' ),
			] : null,
		];
	}

	/** @param callable(array{reasons: array<string, array{sent_at: int, last_at: int, reference: string}>, tries: int, last: array{at: int, test: bool, sent: int, of: int, subject: string, body: string}|null}): array<string, mixed> $change */
	private static function change( callable $change ): void {
		AttentionIndexLock::run(
			self::STATE,
			static function () use ( $change ): void {
				update_option( self::STATE, $change( self::state() ), false );
			}
		);
	}
}
