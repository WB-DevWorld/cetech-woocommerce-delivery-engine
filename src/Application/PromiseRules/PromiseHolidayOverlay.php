<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

use CetechDeliveryEngine\Domain\ServicePromise\{BusinessCalendarVersion, PromiseLimits, ServicePromisePolicy};
use CetechDeliveryEngine\Integrations\PromiseRules\GuidedPromiseRuleMapper;

/**
 * A published rule with the shop's holidays closed as well.
 *
 * Published rules and calendars never change, and the engine checks each reference to them. So this
 * makes detached copies for one calculation, with every reference pointing at the copy. A closure on
 * the rule itself stays closed whatever the holiday list says.
 */
final class PromiseHolidayOverlay {

	/**
	 * @param list<BusinessCalendarVersion> $calendars
	 * @param list<string>                  $dates     Days without delivery (Y-m-d).
	 * @param string                        $today     Earlier days change nothing.
	 * @return array{0: ServicePromisePolicy, 1: list<BusinessCalendarVersion>}
	 */
	public static function apply( ServicePromisePolicy $policy, array $calendars, array $dates, string $today ): array {
		sort( $dates, SORT_STRING );
		$dates = array_values( array_filter( $dates, static fn ( string $date ): bool => $date >= $today ) );
		if ( [] === $dates ) {
			return [ $policy, $calendars ];
		}

		$old = [];
		$new = [];
		foreach ( $calendars as $index => $calendar ) {
			$facts = $calendar->private_facts();
			// On this one a holiday is counted like any other day.
			if ( str_ends_with( $facts['calendar_id'], GuidedPromiseRuleMapper::ALL_DAYS_SUFFIX ) ) {
				continue;
			}
			$dated = [ ...$facts['closed_dates'], ...array_column( $facts['exception_openings'], 'date' ) ];
			$added = array_slice( array_values( array_diff( $dates, $dated ) ), 0, max( 0, PromiseLimits::DATED_EXCEPTIONS - count( $dated ) ) );
			// A day the rule opens specially is closed too when it is a holiday without delivery.
			$facts['closed_dates'] = array_values( array_unique( [ ...$facts['closed_dates'], ...$added, ...array_intersect( $dates, $dated ) ] ) );
			$copy                  = BusinessCalendarVersion::from_array( $facts );
			$old[]                 = $calendar->reference()->private_facts();
			$new[]                 = $copy->reference()->private_facts();
			$calendars[ $index ]   = $copy;
		}

		return [ ServicePromisePolicy::from_array( self::point_to( $policy->private_facts(), $old, $new ) ), $calendars ];
	}

	/**
	 * @param array<mixed>       $facts
	 * @param list<array<mixed>> $old
	 * @param list<array<mixed>> $new
	 * @return array<mixed>
	 */
	private static function point_to( array $facts, array $old, array $new ): array {
		foreach ( $facts as $key => $value ) {
			if ( is_array( $value ) ) {
				$index         = array_search( $value, $old, true );
				$facts[ $key ] = false === $index ? self::point_to( $value, $old, $new ) : $new[ $index ];
			}
		}

		return $facts;
	}
}
