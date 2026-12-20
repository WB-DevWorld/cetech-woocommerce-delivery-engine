<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

use CetechDeliveryEngine\Application\ServicePromise\Calculation\DeterministicPromiseCalculator;
use CetechDeliveryEngine\Application\ServicePromise\Configuration\PromiseConfigurationService;
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\BusinessCalendarVersion;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\PromiseSiteBinding;
use CetechDeliveryEngine\Domain\ServicePromise\ServicePromisePolicy;

/**
 * One published policy at one instant, as calendar days in the site time zone.
 *
 * It runs the existing DeterministicPromiseCalculator on the same hypothetical, quote-free input as
 * the staff preview, so a date shown to a customer is the one staff previewed. It returns null for
 * anything that is not an absolute window: a payment-relative rule, unknown capacity, an
 * ineligible or unavailable result.
 */
final class PromiseRuleWindowCalculator {

	/** Seed of the hypothetical owner; never a customer identity. */
	public const PRINCIPAL = 'promise-rules-date-provider-v1';

	/**
	 * @param list<BusinessCalendarVersion> $calendars
	 * @param array{timezone_data_version: string, runtime_id: string, digest: string} $runtime
	 * @return array{from: string, to: string}|null `Y-m-d` days in $zone.
	 */
	public function window( PromiseSiteBinding $binding, ServicePromisePolicy $policy, array $calendars, RuleTime $at, array $runtime, \DateTimeZone $zone ): ?array {
		// Dates need an order-time anchor; a payment-relative rule keeps the M2 duration text.
		if ( 'payment_confirmed' === $policy->anchor() || 'required' === $policy->capacity_mode() ) { return null; }
		$input = PromiseConfigurationService::hypothetical_input( $binding, $policy, $at, $runtime, self::PRINCIPAL );
		$result = ( new DeterministicPromiseCalculator( $runtime ) )->calculate( $input, $calendars );
		if ( 'absolute_window' !== $result->state() ) { return null; }

		$terminals = $policy->endpoint_terminal_component_ids(); $from = null; $until = null;
		foreach ( $result->private_facts()['body']['terminal_windows'] as $window ) {
			if ( ! in_array( $window['component_id'], $terminals, true ) ) { continue; }
			$start = RuleTime::parse( $window['from'] ); $end = RuleTime::parse( $window['until'] );
			if ( null === $from || $start->compare( $from ) < 0 ) { $from = $start; }
			if ( null === $until || $end->compare( $until ) > 0 ) { $until = $end; }
		}
		if ( null === $from || null === $until ) { return null; }

		return [ 'from' => self::day( $from, $zone ), 'to' => self::day( $until, $zone ) ];
	}

	/** An instant at exactly local midnight is the end of the previous day (a close of `24:00`). */
	public static function day( RuleTime $instant, \DateTimeZone $zone ): string {
		$local = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s.u', $instant->sql(), new \DateTimeZone( 'UTC' ) )->setTimezone( $zone );
		if ( '00:00:00.000000' === $local->format( 'H:i:s.u' ) ) {
			$local = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s.u', RuleTime::from_epoch_microseconds( $instant->epoch_microseconds() - 1 )->sql(), new \DateTimeZone( 'UTC' ) )->setTimezone( $zone );
		}

		return $local->format( 'Y-m-d' );
	}
}
