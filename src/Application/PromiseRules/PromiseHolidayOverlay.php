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
 * the rule itself stays closed whatever the holiday list says. Only a day that the shop's company
 * keeps open (ShopDeliveryDays::open) is a delivery day whatever the rule says.
 */
final class PromiseHolidayOverlay {

	/**
	 * @param list<BusinessCalendarVersion> $calendars
	 * @param list<string>                  $dates     Days without delivery (Y-m-d).
	 * @param string                        $today     Earlier days change nothing.
	 * @param list<string>                  $open      Days with deliveries in any case (Y-m-d). None of them is in $dates.
	 * @return array{0: ServicePromisePolicy, 1: list<BusinessCalendarVersion>}
	 */
	public static function apply( ServicePromisePolicy $policy, array $calendars, array $dates, string $today, array $open = [] ): array {
		sort( $dates, SORT_STRING );
		$coming = static fn ( string $date ): bool => $date >= $today;
		$dates  = array_values( array_filter( $dates, $coming ) );
		$open   = array_values( array_filter( $open, $coming ) );
		if ( [] === $dates && [] === $open ) {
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
			$facts = self::opened( $facts, $open );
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
	 * A day keeps the hours that the rule has for it. One without hours, such as a Sunday, is open all day.
	 *
	 * @param array<string, mixed> $facts
	 * @param list<string>         $dates
	 * @return array<string, mixed>
	 */
	private static function opened( array $facts, array $dates ): array {
		$facts['closed_dates'] = array_values( array_diff( $facts['closed_dates'], $dates ) );
		$special               = array_column( $facts['exception_openings'], 'intervals', 'date' );
		foreach ( $dates as $date ) {
			$weekday = strtolower( gmdate( 'D', (int) strtotime( $date . ' UTC' ) ) );
			$full    = count( $facts['closed_dates'] ) + count( $special ) >= PromiseLimits::DATED_EXCEPTIONS && ! isset( $special[ $date ] );
			if ( [] === ( $special[ $date ] ?? $facts['weekly_openings'][ $weekday ] ) && ! $full ) {
				$special[ $date ] = [ [ 'open' => '00:00', 'close' => '24:00' ] ];
			}
		}
		$facts['exception_openings'] = array_map( static fn ( string $date, array $intervals ): array => [ 'date' => $date, 'intervals' => $intervals ], array_keys( $special ), array_values( $special ) );

		return $facts;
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
