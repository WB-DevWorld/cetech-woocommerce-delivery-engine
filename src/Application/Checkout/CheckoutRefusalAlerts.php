<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Checkout;

use CetechDeliveryEngine\Application\Shipment\AttentionIndexBusyException;
use CetechDeliveryEngine\Application\Shipment\AttentionIndexLock;

/**
 * Refused checkouts that staff have not looked at yet, for Needs Attention.
 *
 * One option holds one entry per reason: how often, first and last time, and the reference of the
 * last refusal, which finds it in the WooCommerce log. Repeated refusals raise a number and never
 * add a row. An entry has no customer, order, product, address or amount. It stays until staff
 * mark it as checked.
 */
final class CheckoutRefusalAlerts {

	public const OPTION = 'cetech_de_checkout_refusal_alerts';

	public const PICKUP_DAY_FAILED = 'pickup_day_failed';

	/**
	 * The most urgent first. `stale_control_revision` is left out: it only means that the pause was
	 * changed while an order was being placed, and the next try works.
	 */
	public const REASONS = [
		'control_unavailable',
		'unsupported_activation_policy',
		self::PICKUP_DAY_FAILED,
		'checkout_revalidation_required',
		'checkout_suspended',
	];

	/** Runs after a refusal was listed, with its reason. The shopper is waiting: do no slow work here. */
	public const RECORDED_ACTION = 'cetech_de_checkout_refusal_recorded';

	/** A shopper waits for this, and whoever holds the lock is mostly recording the same thing. */
	private const LOCK_ATTEMPTS = 4;

	/** Never throws: an alert that cannot be stored must not change what the shopper is told. */
	public function record( string $reason, string $reference = '' ): void {
		if ( ! in_array( $reason, self::REASONS, true ) ) {
			return;
		}

		try {
			$this->change(
				static function ( array $alerts ) use ( $reason, $reference ): array {
					$now               = time();
					$alerts[ $reason ] = [
						'count'     => ( $alerts[ $reason ]['count'] ?? 0 ) + 1,
						'first_at'  => $alerts[ $reason ]['first_at'] ?? $now,
						'last_at'   => $now,
						'reference' => self::reference( $reference ),
					];

					return $alerts;
				}
			);

			do_action( self::RECORDED_ACTION, $reason );
		} catch ( \Throwable ) {
			return;
		}
	}

	/**
	 * Takes away what the staff member saw. Refusals that came in since then stay listed.
	 *
	 * @return bool False when the list was busy and nothing was changed.
	 */
	public function mark_checked( string $reason, int $seen_count, int $seen_first_at ): bool {
		try {
			$this->change(
				static function ( array $alerts ) use ( $reason, $seen_count, $seen_first_at ): array {
					// Another staff member may have checked it already; what is listed now was not seen here.
					if ( ! isset( $alerts[ $reason ] ) || $alerts[ $reason ]['first_at'] !== $seen_first_at ) {
						return $alerts;
					}

					$left = $alerts[ $reason ]['count'] - max( 0, $seen_count );

					if ( $left > 0 ) {
						$alerts[ $reason ]['count']    = $left;
						$alerts[ $reason ]['first_at'] = $alerts[ $reason ]['last_at'];
					} else {
						unset( $alerts[ $reason ] );
					}

					return $alerts;
				}
			);
		} catch ( AttentionIndexBusyException ) {
			return false;
		}

		return true;
	}

	/** The number of reasons, not of refused checkouts, so a busy day does not swell the badge. */
	public function count(): int {
		return count( $this->all() );
	}

	/**
	 * @return array<string, array{count: int, first_at: int, last_at: int, reference: string}> By reason.
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, [] );
		$alerts = [];

		foreach ( self::REASONS as $reason ) {
			$entry = is_array( $stored ) ? ( $stored[ $reason ] ?? null ) : null;

			if ( ! is_array( $entry ) || (int) ( $entry['count'] ?? 0 ) < 1 ) {
				continue;
			}

			$alerts[ $reason ] = [
				'count'     => (int) $entry['count'],
				'first_at'  => (int) ( $entry['first_at'] ?? 0 ),
				'last_at'   => (int) ( $entry['last_at'] ?? 0 ),
				'reference' => self::reference( $entry['reference'] ?? '' ),
			];
		}

		return $alerts;
	}

	/** @param callable(array<string, array{count: int, first_at: int, last_at: int, reference: string}>): array<string, array{count: int, first_at: int, last_at: int, reference: string}> $change */
	private function change( callable $change ): void {
		AttentionIndexLock::run(
			self::OPTION,
			function () use ( $change ): void {
				$current = $this->all();
				$next    = $change( $current );

				if ( $next !== $current ) {
					update_option( self::OPTION, $next, false );
				}
			},
			self::LOCK_ATTEMPTS
		);
	}

	/** Only the shape of our own references, so nothing else can end up in the list. */
	private static function reference( mixed $reference ): string {
		return is_string( $reference ) && 1 === preg_match( '/\A[A-Za-z0-9-]{1,64}\z/', $reference ) ? $reference : '';
	}
}
