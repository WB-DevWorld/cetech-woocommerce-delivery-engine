<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\PromiseSiteTimezone;
use CetechDeliveryEngine\Domain\ServicePromise\{BusinessCalendarVersion, PromiseLeadTimeVariant, PromiseLimits, ServicePromisePolicy};
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\{PromiseRuleClosure, PromiseRuleDraft, PromiseRuleForm, PromiseRuleLeadTime, PromiseRuleScope};

/**
 * Lane L2b's guided rule (PromiseRuleDraft) to and from the engine's immutable versions.
 *
 * One guided version is one format-1 or format-2 ServicePromisePolicy version plus its own
 * BusinessCalendarVersion object (one calendar object per policy version, so publishing a new
 * version never retires the live version's calendar).
 *
 * - **Working days** are whole-day openings (00:00–24:00) in the site zone.
 * - **Closures** are whole days in the site zone (`closed_dates`).
 * - **Cut-off.** A blank cut-off means the whole working day counts (no cut-off). Otherwise there
 *   is one cut-off time for every working day (`local_time`, next opening): the engine has one
 *   cut-off per policy, so different times, or a mix of blank and timed days, are refused, keyed
 *   to the cut-off fields.
 * - **Every day counts, delivered on a delivery day** (`UNIT_DELIVERY_DAYS`). The cut-off and the
 *   lead time run on a second calendar on which every day is open (ALL_DAYS_SUFFIX). A second
 *   component then waits for the next opening of the rule's own calendar. An order on a Sunday
 *   before the cut-off, one day, no Sunday deliveries: Monday.
 * - **Lead times.** Working days become `business_days` on the rule's calendar; calendar days
 *   become `calendar_days`. The default lead time is the graph's own duration, and variants are
 *   format-2 `lead_time_variants`.
 * - **Name** is the service's label (staff-facing; customers see only dates).
 * - **Closure notes** are not stored: the calendar has no field for them, so loaded closures
 *   have empty notes.
 * - **Time zone.** The site zone is normalized (+00:00 is UTC). An unusable offset is refused on
 *   the zone field.
 */
final class GuidedPromiseRuleMapper {

	public const COMPONENT = 'delivery';
	public const SOURCE_ID = 'guided-rule';
	/** Counts the days before the DELIVERY component waits for a delivery day; only with UNIT_DELIVERY_DAYS. */
	public const COUNTING = 'counting';
	/** Ends the id of the calendar on which every day is open. Holidays never close it. */
	public const ALL_DAYS_SUFFIX = '-all-days';

	public static function policy_logical_id( PromiseRuleScope $scope ): string {
		return $scope->is_site() ? 'guided-site' : 'guided-offer-' . $scope->delivery_option_id;
	}

	/**
	 * The calendar object of one policy version. `$attempt` (8 lowercase hex characters) makes it
	 * unique per save, so a save that stored its calendar but not its rule leaves a harmless orphan
	 * instead of blocking the next save of the same version number.
	 */
	public static function calendar_logical_id( PromiseRuleScope $scope, int $policy_version, ?string $attempt = null ): string {
		if ( null !== $attempt && 1 !== preg_match( '/\A[0-9a-f]{8}\z/D', $attempt ) ) { throw new \InvalidArgumentException( 'Invalid calendar attempt.' ); }
		return self::policy_logical_id( $scope ) . '-v' . $policy_version . '-cal' . ( null === $attempt ? '' : '-' . $attempt );
	}

	/**
	 * @param array       $key     The PromiseRuleKeys assignment key the rule is published under.
	 * @param string|null $attempt See calendar_logical_id(); null for a preview, which stores nothing.
	 * @return array{calendars: non-empty-list<BusinessCalendarVersion>, policy: ServicePromisePolicy, timezone: string} The rule's own calendar first.
	 * @throws GuidedRuleInvalid With errors keyed by PromiseRuleForm field ids.
	 */
	public static function to_engine( PromiseRuleDraft $draft, string $site_key, array $key, int $policy_version, ?string $attempt = null ): array {
		$errors = [];
		try { $zone = PromiseSiteTimezone::normalize( $draft->timezone ); } catch ( \InvalidArgumentException $error ) { throw new GuidedRuleInvalid( [ PromiseRuleForm::id( 'zone' ) => $error->getMessage() ] ); }
		if ( strlen( $draft->name ) > 120 || 1 === preg_match( '/[\x00-\x1F\x7F<>]/u', $draft->name ) ) { $errors[ PromiseRuleForm::id( 'name' ) ] = self::tr( 'Use a name of at most 120 characters, without < or >.' ); }

		$times = array_values( array_unique( array_values( $draft->cutoffs ) ) ); $cutoff = null;
		if ( [] !== $times ) {
			if ( 1 !== count( $times ) || count( $draft->cutoffs ) !== count( $draft->working_days ) ) {
				foreach ( $draft->working_days as $day ) { $errors[ PromiseRuleForm::id( 'cutoff-' . $day ) ] = self::tr( 'Use the same cut-off time on every working day, or leave every cut-off blank so the whole working day counts.' ); }
			} else { $cutoff = $times[0]; }
		}

		$closed = [];
		foreach ( $draft->closures as $closure ) {
			$day = new \DateTimeImmutable( $closure->first_day, new \DateTimeZone( 'UTC' ) ); $last = new \DateTimeImmutable( $closure->last_day, new \DateTimeZone( 'UTC' ) );
			for ( $n = 0; $day <= $last && $n <= PromiseLimits::DATED_EXCEPTIONS; $day = $day->modify( '+1 day' ), ++$n ) { $closed[ $day->format( 'Y-m-d' ) ] = true; }
		}
		if ( count( $closed ) > PromiseLimits::DATED_EXCEPTIONS ) { $errors[ PromiseRuleForm::id( 'closure-first-0' ) ] = sprintf( self::tr( 'Closures can cover at most %d days in one rule.' ), PromiseLimits::DATED_EXCEPTIONS ); }
		if ( [] !== $errors ) { throw new GuidedRuleInvalid( $errors ); }
		ksort( $closed, SORT_STRING );

		$weekly = [];
		foreach ( BusinessCalendarVersion::WEEKDAYS as $day ) { $weekly[ $day ] = in_array( $day, $draft->working_days, true ) ? [ [ 'open' => '00:00', 'close' => '24:00' ] ] : []; }
		$calendar = BusinessCalendarVersion::from_array( [ 'format_version' => 1, 'site_id' => $site_key, 'calendar_id' => self::calendar_logical_id( self::scope_of( $draft ), $policy_version, $attempt ), 'version' => 1, 'timezone' => $zone, 'tzdata_version' => timezone_version_get(), 'weekly_openings' => $weekly, 'closed_dates' => array_keys( $closed ), 'exception_openings' => [], 'sources' => [] ] );
		$ref = $calendar->reference()->private_facts(); $calendars = [ $calendar ]; $counting = $ref;
		$on_delivery_day = PromiseRuleDraft::UNIT_DELIVERY_DAYS === $draft->day_unit;
		if ( $on_delivery_day ) {
			$all_days = $calendar->private_facts(); $all_days['calendar_id'] .= self::ALL_DAYS_SUFFIX; $all_days['closed_dates'] = [];
			$all_days['weekly_openings'] = array_fill_keys( BusinessCalendarVersion::WEEKDAYS, [ [ 'open' => '00:00', 'close' => '24:00' ] ] );
			$calendars[] = BusinessCalendarVersion::from_array( $all_days ); $counting = $calendars[1]->reference()->private_facts();
		}
		$unit = PromiseRuleDraft::UNIT_WORKING_DAYS === $draft->day_unit ? 'business_days' : 'calendar_days';
		$duration = static fn( PromiseRuleLeadTime $lead ): array => [ 'format_version' => 1, 'min' => $lead->min_days, 'max' => $lead->max_days, 'unit' => $unit, 'calendar' => $counting ];
		$source = [ 'format_version' => 1, 'site_id' => $site_key, 'source_id' => self::SOURCE_ID, 'version' => 1, 'digest' => hash( 'sha256', 'cetech-guided-promise-rule-source-v1' ) ];
		$component = [ 'format_version' => 1, 'component_id' => self::COMPONENT, 'role' => 'final_mile', 'duration' => $duration( $draft->default_lead_time ), 'operating_calendar' => null, 'completion_window_rule' => 'none', 'predecessors' => [], 'endpoint' => $key['endpoint'], 'endpoint_kind' => $key['endpoint_kind'], 'source' => $source ];
		$components = [ $component ];
		if ( $on_delivery_day ) {
			// Zero working days is the next opening: the day itself when it has deliveries.
			$components = [
				[ 'component_id' => self::COUNTING, 'role' => 'buffer', 'endpoint' => self::COUNTING, 'endpoint_kind' => 'handover' ] + $component,
				[ 'duration' => [ 'format_version' => 1, 'min' => 0, 'max' => 0, 'unit' => 'business_days', 'calendar' => $ref ], 'predecessors' => [ self::COUNTING ] ] + $component,
			];
		}
		$facts = [
			'format_version' => [] === $draft->lead_time_variants ? ServicePromisePolicy::FORMAT : ServicePromisePolicy::FORMAT_LEAD_TIME_VARIANTS,
			'site_id' => $site_key, 'policy_id' => self::policy_logical_id( self::scope_of( $draft ) ), 'version' => $policy_version,
			'effective_from' => self::utc( $draft->effective_from, $zone ), 'effective_until' => null === $draft->effective_until ? null : self::utc( $draft->effective_until, $zone ),
			'service' => [ 'format_version' => 1, 'kind' => $key['service_kind'], 'code' => $key['service_code'], 'customer_label' => trim( $draft->name ) ],
			'anchor' => 'order_accepted', 'endpoint' => $key['endpoint'], 'endpoint_kind' => $key['endpoint_kind'], 'endpoint_terminal_component_ids' => [ self::COMPONENT ],
			'scope' => [ 'kind' => 'global', 'target_id' => null ], 'promise_timezone' => $zone,
			'graph' => [ 'format_version' => 1, 'components' => $components, 'terminal_component_ids' => [ self::COMPONENT ] ],
			'calendars' => array_map( static fn( BusinessCalendarVersion $one ): array => $one->reference()->private_facts(), $calendars ),
			'cutoff' => null === $cutoff ? null : [ 'kind' => 'local_time', 'calendar' => $counting, 'time' => $cutoff, 'missed_window_rule' => 'next_opening' ],
			'day_constraint' => 'none', 'promise_required' => false, 'late_payment_rule' => 'refuse_if_infeasible', 'capacity_mode' => 'none', 'capacity_source' => null,
		];
		if ( [] !== $draft->lead_time_variants ) {
			$facts['lead_time_variants'] = array_map( static fn( PromiseRuleLeadTime $lead ): array => PromiseLeadTimeVariant::create( $lead->delivery_area_id, $lead->fulfilment_profile, $components[0]['component_id'], $duration( $lead ) )->private_facts(), $draft->lead_time_variants );
		}
		try { $policy = ServicePromisePolicy::from_array( $facts ); } catch ( \InvalidArgumentException ) {
			throw new GuidedRuleInvalid( [ PromiseRuleForm::id( 'option' ) => self::tr( 'This Delivery Option is set up with a technical service that guided rules cannot describe. Use the technical editor for it.' ) ] );
		}

		return [ 'calendars' => $calendars, 'policy' => $policy, 'timezone' => $zone ];
	}

	public static function from_engine( ServicePromisePolicy $policy, BusinessCalendarVersion $calendar, PromiseRuleScope $scope ): PromiseRuleDraft {
		$facts = $policy->private_facts(); $cal = $calendar->private_facts(); $zone = $facts['promise_timezone'];
		$working = []; foreach ( BusinessCalendarVersion::WEEKDAYS as $day ) { if ( [] !== $cal['weekly_openings'][ $day ] ) { $working[] = $day; } }
		$cutoffs = []; if ( null !== $facts['cutoff'] && 'local_time' === $facts['cutoff']['kind'] ) { foreach ( $working as $day ) { $cutoffs[ $day ] = $facts['cutoff']['time']; } }
		$closures = []; $first = null; $previous = null;
		foreach ( $cal['closed_dates'] as $date ) {
			if ( null !== $previous && ( new \DateTimeImmutable( $previous, new \DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d' ) === $date ) { $previous = $date; continue; }
			if ( null !== $first ) { $closures[] = new PromiseRuleClosure( $first, $previous, '' ); }
			$first = $date; $previous = $date;
		}
		if ( null !== $first ) { $closures[] = new PromiseRuleClosure( $first, $previous, '' ); }
		$durations = array_column( $facts['graph']['components'], 'duration', 'component_id' ); $on_delivery_day = isset( $durations[ self::COUNTING ] );
		$duration = $durations[ self::COUNTING ] ?? $facts['graph']['components'][0]['duration'];
		$variants = [];
		foreach ( $policy->lead_time_variants() as $variant ) { $d = $variant->duration()->private_facts(); $variants[] = new PromiseRuleLeadTime( $variant->destination_zone_id(), $variant->fulfilment_availability(), $d['min'], $d['max'] ); }

		return new PromiseRuleDraft(
			$facts['service']['customer_label'], $scope, $working, $cutoffs, $closures,
			match ( true ) { $on_delivery_day => PromiseRuleDraft::UNIT_DELIVERY_DAYS, 'calendar_days' === $duration['unit'] => PromiseRuleDraft::UNIT_CALENDAR_DAYS, default => PromiseRuleDraft::UNIT_WORKING_DAYS },
			new PromiseRuleLeadTime( null, null, $duration['min'], $duration['max'] ), $variants,
			self::local( $facts['effective_from'], $zone ), null === $facts['effective_until'] ? null : self::local( $facts['effective_until'], $zone ), $zone
		);
	}

	/** `Y-m-d H:i` local to `Y-m-d H:i:s.u` UTC. */
	public static function utc( string $local, string $zone ): string {
		return PromiseRuleDraft::local( $local, $zone )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
	}

	/** `Y-m-d H:i:s.u` UTC to `Y-m-d H:i` local. */
	public static function local( string $utc, string $zone ): string {
		return \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s.u', $utc, new \DateTimeZone( 'UTC' ) )->setTimezone( new \DateTimeZone( $zone ) )->format( 'Y-m-d H:i' );
	}

	private static function scope_of( PromiseRuleDraft $draft ): PromiseRuleScope { return $draft->scope; }

	private static function tr( string $text ): string { return function_exists( '__' ) ? __( $text, 'cetech-woocommerce-delivery-engine' ) : $text; }
}
