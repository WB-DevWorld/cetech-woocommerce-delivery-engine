<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * Staff wording for the promise-rules screen: state in text (never colour alone), scope names,
 * rule summaries and site-time-zone date labels.
 */
final class PromiseRulesWording {

	private const DATE_TIME = 'D j M Y, H:i';
	private const DATE      = 'D j M Y';

	public function __construct(
		private \DateTimeZone $zone,
		private PromiseRulesCatalog $catalog
	) {
	}

	public function zone(): \DateTimeZone {
		return $this->zone;
	}

	public function state_label( string $state ): string {
		return match ( $state ) {
			PromiseRuleVersionSummary::DRAFT     => __( 'Draft', 'cetech-woocommerce-delivery-engine' ),
			PromiseRuleVersionSummary::SCHEDULED => __( 'Scheduled', 'cetech-woocommerce-delivery-engine' ),
			PromiseRuleVersionSummary::PUBLISHED => __( 'Published', 'cetech-woocommerce-delivery-engine' ),
			PromiseRuleVersionSummary::RETIRED   => __( 'Retired', 'cetech-woocommerce-delivery-engine' ),
			default                              => __( 'Unknown state', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	public function scope_label( PromiseRuleScope $scope ): string {
		if ( $scope->is_site() ) {
			return __( 'Whole site (every Delivery Option without its own rule)', 'cetech-woocommerce-delivery-engine' );
		}

		$label = $this->catalog->delivery_options()[ $scope->delivery_option_id ] ?? null;

		return null === $label
			/* translators: %d: Delivery Option id. */
			? sprintf( __( 'Delivery Option %d (not active)', 'cetech-woocommerce-delivery-engine' ), $scope->delivery_option_id )
			: $label;
	}

	public function customer_dates_label( bool $on ): string {
		return $on ? __( 'Customer dates on', 'cetech-woocommerce-delivery-engine' ) : __( 'Customer dates off', 'cetech-woocommerce-delivery-engine' );
	}

	/** For example "Published · Applies to: Standard Delivery · Customer dates off". */
	public function state_line( PromiseRuleVersionSummary $summary, bool $customer_dates_on ): string {
		$state = PromiseRuleVersionSummary::SCHEDULED === $summary->state
			/* translators: %s: the date and time the version starts, for example "Mon 1 Dec 2026, 09:00". */
			? sprintf( __( 'Scheduled for %s', 'cetech-woocommerce-delivery-engine' ), $this->local( $summary->effective_from ) )
			: $this->state_label( $summary->state );

		return implode(
			' · ',
			[
				$state,
				/* translators: %s: where the rule applies, for example a Delivery Option name. */
				sprintf( __( 'Applies to: %s', 'cetech-woocommerce-delivery-engine' ), $this->scope_label( $summary->scope ) ),
				$this->customer_dates_label( $customer_dates_on ),
			]
		);
	}

	public function effective_text( string $from, ?string $until ): string {
		return null === $until
			/* translators: %s: start date and time. */
			? sprintf( __( 'From %s, with no end date', 'cetech-woocommerce-delivery-engine' ), $this->local( $from ) )
			/* translators: 1: start date and time, 2: end date and time. */
			: sprintf( __( 'From %1$s until %2$s', 'cetech-woocommerce-delivery-engine' ), $this->local( $from ), $this->local( $until ) );
	}

	public function saved_text( PromiseRuleVersionSummary $summary ): string {
		$who = $this->user_label( $summary->author_user_id );
		if ( null === $summary->changed_at ) {
			/* translators: %s: staff member name. */
			return sprintf( __( 'Saved by %s (time not recorded)', 'cetech-woocommerce-delivery-engine' ), $who );
		}

		/* translators: 1: staff member name, 2: date and time. */
		return sprintf( __( 'Saved by %1$s on %2$s', 'cetech-woocommerce-delivery-engine' ), $who, $this->instant( $summary->changed_at ) );
	}

	public function user_label( int $user_id ): string {
		if ( $user_id < 1 ) {
			return __( 'an unknown user', 'cetech-woocommerce-delivery-engine' );
		}
		$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
		$name = is_object( $user ) && isset( $user->display_name ) && is_string( $user->display_name ) ? trim( $user->display_name ) : '';

		/* translators: %d: WordPress user id. */
		return '' !== $name ? $name : sprintf( __( 'user %d', 'cetech-woocommerce-delivery-engine' ), $user_id );
	}

	/** @return list<string> One line per working day, for example "Monday: cut-off 15:00". */
	public function working_days_lines( PromiseRuleDraft $rule ): array {
		$lines = [];
		foreach ( $rule->working_days as $day ) {
			$lines[] = isset( $rule->cutoffs[ $day ] )
				/* translators: 1: weekday name, 2: cut-off time such as 15:00. */
				? sprintf( __( '%1$s: cut-off %2$s', 'cetech-woocommerce-delivery-engine' ), PromiseRuleForm::day_label( $day ), $rule->cutoffs[ $day ] )
				/* translators: %s: weekday name. */
				: sprintf( __( '%s: no cut-off, every order that day counts', 'cetech-woocommerce-delivery-engine' ), PromiseRuleForm::day_label( $day ) );
		}
		if ( PromiseRuleDraft::UNIT_DELIVERY_DAYS === $rule->day_unit && [] !== $rule->cutoffs && count( $rule->working_days ) < 7 ) {
			/* translators: %s: cut-off time such as 15:00. */
			$lines[] = sprintf( __( 'Other days: no deliveries, the same cut-off %s', 'cetech-woocommerce-delivery-engine' ), array_values( $rule->cutoffs )[0] );
		}

		return $lines;
	}

	/** @return list<string> */
	public function closure_lines( PromiseRuleDraft $rule ): array {
		$lines = [];
		foreach ( $rule->closures as $closure ) {
			$days = $closure->first_day === $closure->last_day
				? $this->day( $closure->first_day )
				/* translators: 1: first closed day, 2: last closed day. */
				: sprintf( __( '%1$s to %2$s', 'cetech-woocommerce-delivery-engine' ), $this->day( $closure->first_day ), $this->day( $closure->last_day ) );
			$lines[] = '' === $closure->note ? $days : $days . ' (' . $closure->note . ')';
		}

		return $lines;
	}

	/** @return list<string> The default first, then each variant, for example "Area North, In warehouse: 2 to 4 working days". */
	public function lead_time_lines( PromiseRuleDraft $rule ): array {
		$default = $rule->default_lead_time;
		$lines   = [
			/* translators: %s: lead-time range such as "2 to 4 working days". */
			sprintf( __( 'Default, for any Delivery Area and fulfilment profile: %s', 'cetech-woocommerce-delivery-engine' ), $this->days_range( $default->min_days, $default->max_days, $rule->day_unit ) ),
		];
		foreach ( $rule->lead_time_variants as $lead ) {
			$area    = null === $lead->delivery_area_id ? __( 'Any Delivery Area', 'cetech-woocommerce-delivery-engine' ) : $this->area_label( $lead->delivery_area_id );
			$profile = null === $lead->fulfilment_profile ? __( 'any fulfilment profile', 'cetech-woocommerce-delivery-engine' ) : $this->profile_label( $lead->fulfilment_profile );
			$lines[] = sprintf(
				/* translators: 1: Delivery Area, 2: fulfilment profile, 3: lead-time range such as "2 to 4 working days". */
				__( '%1$s, %2$s: %3$s', 'cetech-woocommerce-delivery-engine' ),
				$area,
				$profile,
				$this->days_range( $lead->min_days, $lead->max_days, $rule->day_unit )
			);
		}

		return $lines;
	}

	public function days_range( int $min, int $max, string $unit ): string {
		if ( PromiseRuleDraft::UNIT_DELIVERY_DAYS === $unit ) {
			/* translators: %s: number of days such as "1 calendar day" or "2 to 4 calendar days". */
			return sprintf( __( '%s, then the first working day', 'cetech-woocommerce-delivery-engine' ), $this->days_range( $min, $max, PromiseRuleDraft::UNIT_CALENDAR_DAYS ) );
		}
		$working = PromiseRuleDraft::UNIT_WORKING_DAYS === $unit;
		if ( $min === $max ) {
			return $working
				/* translators: %d: number of working days. */
				? sprintf( _n( '%d working day', '%d working days', $max, 'cetech-woocommerce-delivery-engine' ), $max )
				/* translators: %d: number of calendar days. */
				: sprintf( _n( '%d calendar day', '%d calendar days', $max, 'cetech-woocommerce-delivery-engine' ), $max );
		}

		return $working
			/* translators: 1: minimum days, 2: maximum days. */
			? sprintf( __( '%1$d to %2$d working days', 'cetech-woocommerce-delivery-engine' ), $min, $max )
			/* translators: 1: minimum days, 2: maximum days. */
			: sprintf( __( '%1$d to %2$d calendar days', 'cetech-woocommerce-delivery-engine' ), $min, $max );
	}

	public function area_label( int $id ): string {
		/* translators: %d: Delivery Area id. */
		return $this->catalog->delivery_areas()[ $id ] ?? sprintf( __( 'Delivery Area %d (not active)', 'cetech-woocommerce-delivery-engine' ), $id );
	}

	public function profile_label( string $code ): string {
		return $this->catalog->fulfilment_profiles()[ $code ] ?? $code;
	}

	public function option_label( int $id ): string {
		/* translators: %d: Delivery Option id. */
		return $this->catalog->delivery_options()[ $id ] ?? sprintf( __( 'Delivery Option %d (not active)', 'cetech-woocommerce-delivery-engine' ), $id );
	}

	/** A site-local `Y-m-d H:i` as staff read it. */
	public function local( string $value ): string {
		try {
			return $this->format( PromiseRuleDraft::local( $value, $this->zone->getName() ), self::DATE_TIME );
		} catch ( \Throwable ) {
			return $value;
		}
	}

	public function instant( \DateTimeImmutable $at ): string {
		return $this->format( $at->setTimezone( $this->zone ), self::DATE_TIME );
	}

	public function day( string $date ): string {
		try {
			return $this->format( PromiseRuleDraft::local( $date . ' 12:00', $this->zone->getName() ), self::DATE );
		} catch ( \Throwable ) {
			return $date;
		}
	}

	/** The time zone line shown beside every time field. */
	public function zone_text(): string {
		$offset = ( new \DateTimeImmutable( 'now', $this->zone ) )->format( 'P' );
		$name   = $this->zone->getName();

		return $name === $offset
			/* translators: %s: UTC offset such as +00:00. */
			? sprintf( __( 'Times are in the site time zone, UTC%s.', 'cetech-woocommerce-delivery-engine' ), $offset )
			/* translators: 1: time zone name such as Africa/Accra, 2: UTC offset such as +00:00. */
			: sprintf( __( 'Times are in the site time zone, %1$s (UTC%2$s now).', 'cetech-woocommerce-delivery-engine' ), $name, $offset );
	}

	private function format( \DateTimeImmutable $at, string $pattern ): string {
		if ( function_exists( 'wp_date' ) ) {
			$label = wp_date( $pattern, $at->getTimestamp(), $this->zone );
			if ( is_string( $label ) && '' !== $label ) {
				return $label;
			}
		}

		return $at->setTimezone( $this->zone )->format( $pattern );
	}
}
