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

	/** Units whose completion is the exact instant the work ends (not the start of an opening). */
	public const MINUTE_UNITS = [ 'business_minutes', 'elapsed_minutes' ];

	private \Closure $closed_days;

	private \Closure $open_days;

	/**
	 * @param (callable(?int): list<string>)|null $closed_days The shop's holidays without delivery to a Delivery Area (Y-m-d).
	 * @param (callable(): list<string>)|null     $open_days   Days with deliveries whatever the rule says.
	 */
	public function __construct( ?callable $closed_days = null, ?callable $open_days = null ) {
		$this->open_days = \Closure::fromCallable( $open_days ?? static fn(): array => [] );
		$this->closed_days = \Closure::fromCallable( $closed_days ?? static fn( ?int $delivery_area_id ): array => [] );
	}

	/** @return list<string> */
	public function closed_days( ?int $delivery_area_id = null ): array { return ( $this->closed_days )( $delivery_area_id ); }

	/**
	 * @param list<BusinessCalendarVersion> $calendars
	 * @param array{timezone_data_version: string, runtime_id: string, digest: string} $runtime
	 * @return array{from: string, to: string}|null `Y-m-d` days in $zone.
	 */
	public function window( PromiseSiteBinding $binding, ServicePromisePolicy $policy, array $calendars, RuleTime $at, array $runtime, \DateTimeZone $zone, ?int $delivery_area_id = null ): ?array {
		// Dates need an order-time anchor; a payment-relative rule keeps the M2 duration text.
		if ( 'payment_confirmed' === $policy->anchor() || 'required' === $policy->capacity_mode() ) { return null; }
		[ $policy, $calendars ] = PromiseHolidayOverlay::apply( $policy, $calendars, $this->closed_days( $delivery_area_id ), self::day( $at, $zone ), ( $this->open_days )() );
		$input = PromiseConfigurationService::hypothetical_input( $binding, $policy, $at, $runtime, self::PRINCIPAL );
		$result = ( new DeterministicPromiseCalculator( $runtime ) )->calculate( $input, $calendars );
		if ( 'absolute_window' !== $result->state() ) { return null; }

		$terminals = $policy->endpoint_terminal_component_ids(); $from = null; $until = null; $units = [];
		// An absolute window carries no unit: it is the duration unit of its component.
		foreach ( $policy->private_facts()['graph']['components'] as $component ) { $units[ $component['component_id'] ] = $component['duration']['unit']; }
		foreach ( $result->private_facts()['body']['terminal_windows'] as $window ) {
			if ( ! in_array( $window['component_id'], $terminals, true ) ) { continue; }
			$minutes = in_array( $units[ $window['component_id'] ] ?? 'elapsed_minutes', self::MINUTE_UNITS, true );
			$start = self::day( RuleTime::parse( $window['from'] ), $zone, $minutes ); $end = self::day( RuleTime::parse( $window['until'] ), $zone, $minutes );
			if ( null === $from || strcmp( $start, $from ) < 0 ) { $from = $start; }
			if ( null === $until || strcmp( $end, $until ) > 0 ) { $until = $end; }
		}
		if ( null === $from || null === $until ) { return null; }

		return [ 'from' => $from, 'to' => $until ];
	}

	/**
	 * The local calendar day of an instant.
	 *
	 * - **Day units** (`business_days`, `calendar_days`): an instant at exactly local midnight belongs
	 *   to the day it starts. A business-day completion is the start of an opening, so with whole-day
	 *   openings (guided rules) a completion at Monday 00:00 after a weekend is a Monday delivery.
	 * - **Minute units** (`$minute_unit`): the completion is the exact end of the work, so an instant
	 *   at exactly local midnight is the end of the previous day (work ending at a `24:00` close).
	 */
	public static function day( RuleTime $instant, \DateTimeZone $zone, bool $minute_unit = false ): string {
		if ( $minute_unit ) { $instant = RuleTime::from_epoch_microseconds( $instant->epoch_microseconds() - 1 ); }
		return \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s.u', $instant->sql(), new \DateTimeZone( 'UTC' ) )->setTimezone( $zone )->format( 'Y-m-d' );
	}
}
