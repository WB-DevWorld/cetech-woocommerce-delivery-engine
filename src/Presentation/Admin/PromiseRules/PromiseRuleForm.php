<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * The guided promise-rule form: bounded transport, the values to show again, and validation.
 *
 * Entered values are kept exactly (trimmed) so a refused save shows them again. Validation
 * returns errors keyed by the id of the field they belong to, in page order, so the screen can
 * show each error next to its field and link to it from the page summary. Nothing is defaulted:
 * an empty form has no figures in it.
 */
final class PromiseRuleForm {

	public const MAX_ROWS        = 60;
	public const MAX_LEAD_DAYS   = 730;
	public const MAX_CLOSED_DAYS = 366;
	public const NAME_LENGTH     = 120;
	public const NOTE_LENGTH     = 200;
	public const REASON_LENGTH   = 256;
	public const ANY             = 'any';
	public const UNKNOWN         = 'unknown';

	public const ID_PREFIX = 'promise-rules-';

	/** @var array<string, string> */
	private array $scalars;

	/** @var array<string, string> */
	private array $working_days;

	/** @var array<string, string> */
	private array $cutoffs;

	/** @var list<array{first: string, last: string, note: string}> */
	private array $closures;

	/** @var list<array{area: string, profile: string, min: string, max: string}> */
	private array $lead_times;

	/** @var list<string> */
	private array $setup_options = [];

	private bool $too_many_closures   = false;
	private bool $too_many_lead_times = false;

	private const SCALARS = [ 'rule_name', 'rule_scope', 'rule_option', 'day_unit', 'lead_default_min', 'lead_default_max', 'from_date', 'from_time', 'until_date', 'until_time', 'change_note', 'revision', 'base_key', 'latest_revision', 'latest_key', 'preview_date', 'preview_time', 'preview_option', 'preview_area', 'preview_profile', 'reason', 'version_key', 'setup_revision' ];

	/**
	 * @param array<string, string>                                                $scalars
	 * @param array<string, string>                                                $working_days
	 * @param array<string, string>                                                $cutoffs
	 * @param list<array{first: string, last: string, note: string}>               $closures
	 * @param list<array{area: string, profile: string, min: string, max: string}> $lead_times
	 */
	private function __construct( array $scalars, array $working_days, array $cutoffs, array $closures, array $lead_times, private string $timezone ) {
		$this->scalars      = $scalars;
		$this->working_days = $working_days;
		$this->cutoffs      = $cutoffs;
		$this->closures     = $closures;
		$this->lead_times   = $lead_times;
	}

	public static function blank( string $timezone ): self {
		return new self( array_fill_keys( self::SCALARS, '' ), [], [], [], [], $timezone );
	}

	/**
	 * Strict scalar transport: every value is a bounded string or a bounded list of strings.
	 * A value of the wrong shape is read as empty, so it can never become a figure.
	 *
	 * @param array<mixed> $post
	 */
	public static function from_post( array $post, string $timezone ): self {
		$scalars = [];
		foreach ( self::SCALARS as $key ) {
			$scalars[ $key ] = self::text( $post[ $key ] ?? '' );
		}

		$working_days = [];
		$cutoffs      = [];
		$days_in      = is_array( $post['working_day'] ?? null ) ? $post['working_day'] : [];
		$cutoffs_in   = is_array( $post['cutoff'] ?? null ) ? $post['cutoff'] : [];
		foreach ( PromiseRuleDraft::WEEKDAYS as $day ) {
			if ( '1' === self::text( $days_in[ $day ] ?? '' ) ) {
				$working_days[ $day ] = '1';
			}
			$cutoff = self::text( $cutoffs_in[ $day ] ?? '' );
			if ( '' !== $cutoff ) {
				$cutoffs[ $day ] = $cutoff;
			}
		}

		$form = new self( $scalars, $working_days, $cutoffs, [], [], $timezone );

		$closure_rows = self::rows( $post, [ 'first' => 'closure_first', 'last' => 'closure_last', 'note' => 'closure_note' ] );
		$lead_rows    = self::rows( $post, [ 'area' => 'lead_area', 'profile' => 'lead_profile', 'min' => 'lead_min', 'max' => 'lead_max' ] );

		$form->too_many_closures   = count( $closure_rows ) > self::MAX_ROWS;
		$form->too_many_lead_times = count( $lead_rows ) > self::MAX_ROWS;
		$setup_in = is_array( $post['setup_option'] ?? null ) ? array_values( $post['setup_option'] ) : [];
		foreach ( array_slice( $setup_in, 0, 200 ) as $option ) {
			$option = self::text( $option );
			if ( '' !== $option ) {
				$form->setup_options[] = $option;
			}
		}
		$form->closures            = array_slice( $closure_rows, 0, self::MAX_ROWS );
		$form->lead_times          = array_slice( $lead_rows, 0, self::MAX_ROWS );

		return $form;
	}

	/** The values of a saved version, to edit it as the base of a new draft. */
	public static function from_rule( PromiseRuleDraft $rule, string $revision, string $base_key ): self {
		$form                          = self::blank( $rule->timezone );
		$form->scalars['rule_name']    = $rule->name;
		$form->scalars['rule_scope']   = $rule->scope->is_site() ? PromiseRuleScope::SITE : PromiseRuleScope::DELIVERY_OPTION;
		$form->scalars['rule_option']  = $rule->scope->is_site() ? '' : (string) $rule->scope->delivery_option_id;
		$form->scalars['day_unit']     = $rule->day_unit;
		[ $form->scalars['from_date'], $form->scalars['from_time'] ] = explode( ' ', $rule->effective_from );
		if ( null !== $rule->effective_until ) {
			[ $form->scalars['until_date'], $form->scalars['until_time'] ] = explode( ' ', $rule->effective_until );
		}
		$form->scalars['revision'] = $revision;
		$form->scalars['base_key'] = $base_key;
		foreach ( $rule->working_days as $day ) {
			$form->working_days[ $day ] = '1';
		}
		$form->cutoffs = $rule->cutoffs;
		foreach ( $rule->closures as $closure ) {
			$form->closures[] = [ 'first' => $closure->first_day, 'last' => $closure->last_day === $closure->first_day ? '' : $closure->last_day, 'note' => $closure->note ];
		}
		$form->scalars['lead_default_min'] = (string) $rule->default_lead_time->min_days;
		$form->scalars['lead_default_max'] = (string) $rule->default_lead_time->max_days;
		foreach ( $rule->lead_time_variants as $lead ) {
			$form->lead_times[] = [ 'area' => null === $lead->delivery_area_id ? self::ANY : (string) $lead->delivery_area_id, 'profile' => $lead->fulfilment_profile ?? self::ANY, 'min' => (string) $lead->min_days, 'max' => (string) $lead->max_days ];
		}

		return $form;
	}

	public function timezone(): string {
		return $this->timezone;
	}

	public function value( string $key ): string {
		return $this->scalars[ $key ] ?? '';
	}

	public function with_value( string $key, string $value ): self {
		$copy                  = clone $this;
		$copy->scalars[ $key ] = $value;

		return $copy;
	}

	public function is_working_day( string $day ): bool {
		return isset( $this->working_days[ $day ] );
	}

	public function cutoff( string $day ): string {
		return $this->cutoffs[ $day ] ?? '';
	}

	/**
	 * Rows to show: the entered rows without blank ones, then `$blank` empty rows (at least one row in all).
	 *
	 * @return list<array{first: string, last: string, note: string}>
	 */
	public function closure_rows( int $blank = 0 ): array {
		$rows = array_values( array_filter( $this->closures, static fn ( array $row ): bool => ! self::blank_closure( $row ) ) );

		return self::pad( $rows, $blank, [ 'first' => '', 'last' => '', 'note' => '' ] );
	}

	/**
	 * @return list<array{area: string, profile: string, min: string, max: string}>
	 */
	public function lead_time_rows( int $blank = 0 ): array {
		$rows = array_values( array_filter( $this->lead_times, static fn ( array $row ): bool => ! self::blank_lead_time( $row ) ) );

		return self::pad( $rows, $blank, [ 'area' => self::ANY, 'profile' => self::ANY, 'min' => '', 'max' => '' ] );
	}

	public static function id( string $suffix ): string {
		return self::ID_PREFIX . $suffix;
	}

	/**
	 * @return array{rule: ?PromiseRuleDraft, errors: array<string, string>}
	 */
	public function validate( PromiseRulesCatalog $catalog ): array {
		$errors = [];

		$name = $this->value( 'rule_name' );
		if ( '' === $name ) {
			$errors[ self::id( 'name' ) ] = __( 'Enter a name for this rule so staff can recognise it in the version list.', 'cetech-woocommerce-delivery-engine' );
		} elseif ( ! self::plain( $name, self::NAME_LENGTH ) ) {
			/* translators: %d: maximum number of characters. */
			$errors[ self::id( 'name' ) ] = sprintf( __( 'Use up to %d letters, numbers and spaces in the name, without angle brackets.', 'cetech-woocommerce-delivery-engine' ), self::NAME_LENGTH );
		}

		$scope = null;
		if ( PromiseRuleScope::SITE === $this->value( 'rule_scope' ) ) {
			$scope = PromiseRuleScope::site();
		} elseif ( PromiseRuleScope::DELIVERY_OPTION === $this->value( 'rule_scope' ) ) {
			$option = self::positive( $this->value( 'rule_option' ) );
			if ( null === $option || ! isset( $catalog->delivery_options()[ $option ] ) ) {
				$errors[ self::id( 'option' ) ] = __( 'Choose the Delivery Option this rule applies to.', 'cetech-woocommerce-delivery-engine' );
			} else {
				$scope = PromiseRuleScope::delivery_option( $option );
			}
		} else {
			$errors[ self::id( 'scope-site' ) ] = __( 'Choose whether this rule applies to the whole site or to one Delivery Option.', 'cetech-woocommerce-delivery-engine' );
		}

		$working = [];
		foreach ( PromiseRuleDraft::WEEKDAYS as $day ) {
			if ( $this->is_working_day( $day ) ) {
				$working[] = $day;
			}
		}
		if ( [] === $working ) {
			$errors[ self::id( 'day-mon' ) ] = __( 'Choose at least one working day. Lead times and cut-offs are counted on working days.', 'cetech-woocommerce-delivery-engine' );
		}
		$cutoffs = [];
		foreach ( PromiseRuleDraft::WEEKDAYS as $day ) {
			$cutoff = $this->cutoff( $day );
			if ( '' === $cutoff ) {
				continue;
			}
			if ( ! PromiseRuleDraft::is_time( $cutoff ) ) {
				/* translators: %s: weekday name, for example Monday. */
				$errors[ self::id( 'cutoff-' . $day ) ] = sprintf( __( 'Enter the %s cut-off as hours and minutes in 24-hour time, or leave it blank.', 'cetech-woocommerce-delivery-engine' ), self::day_label( $day ) );
			} elseif ( ! $this->is_working_day( $day ) ) {
				/* translators: %1$s: weekday name, for example Monday. */
				$errors[ self::id( 'cutoff-' . $day ) ] = sprintf( __( '%1$s is not a working day. Remove its cut-off time or mark %1$s as a working day.', 'cetech-woocommerce-delivery-engine' ), self::day_label( $day ) );
			} else {
				$cutoffs[ $day ] = $cutoff;
			}
		}

		$closures = $this->validate_closures( $errors );

		$unit = $this->value( 'day_unit' );
		if ( ! in_array( $unit, PromiseRuleDraft::UNITS, true ) ) {
			$errors[ self::id( 'unit' ) ] = __( 'Choose how lead time is counted: working days or calendar days.', 'cetech-woocommerce-delivery-engine' );
		}
		$default_lead = $this->validate_default_lead_time( $errors );
		$variants     = $this->validate_lead_time_variants( $catalog, $errors );

		$from = $this->validate_moment( 'from', true, $errors );
		$until = $this->validate_moment( 'until', false, $errors );
		if ( null !== $from && null !== $until && $until <= $from ) {
			$errors[ self::id( 'until-date' ) ] = __( 'The end must be after the start. Leave both end fields blank for no end.', 'cetech-woocommerce-delivery-engine' );
		}

		if ( ! self::plain( $this->value( 'change_note' ), self::REASON_LENGTH, true ) ) {
			/* translators: %d: maximum number of characters. */
			$errors[ self::id( 'change-note' ) ] = sprintf( __( 'Keep the change note under %d characters, without angle brackets.', 'cetech-woocommerce-delivery-engine' ), self::REASON_LENGTH );
		}

		if ( [] !== $errors || null === $scope || null === $from || null === $default_lead ) {
			return [ 'rule' => null, 'errors' => $errors ];
		}

		return [
			'rule'   => new PromiseRuleDraft( $name, $scope, $working, $cutoffs, $closures, $unit, $default_lead, $variants, $from, $until, $this->timezone ),
			'errors' => [],
		];
	}

	/**
	 * @return array{query: ?PromiseRulePreviewQuery, errors: array<string, string>}
	 */
	public function validate_preview( PromiseRulesCatalog $catalog ): array {
		$errors = [];
		$at     = $this->validate_moment( 'preview', true, $errors );
		$option = self::positive( $this->value( 'preview_option' ) );
		if ( null === $option || ! isset( $catalog->delivery_options()[ $option ] ) ) {
			$errors[ self::id( 'preview-option' ) ] = __( 'Choose the Delivery Option the test order uses.', 'cetech-woocommerce-delivery-engine' );
		}
		$area = null;
		if ( self::UNKNOWN !== $this->value( 'preview_area' ) && '' !== $this->value( 'preview_area' ) ) {
			$area = self::positive( $this->value( 'preview_area' ) );
			if ( null === $area || ! isset( $catalog->delivery_areas()[ $area ] ) ) {
				$errors[ self::id( 'preview-area' ) ] = __( 'Choose a Delivery Area from the list, or "Not known".', 'cetech-woocommerce-delivery-engine' );
			}
		}
		$profile = null;
		if ( self::UNKNOWN !== $this->value( 'preview_profile' ) && '' !== $this->value( 'preview_profile' ) ) {
			$profile = $this->value( 'preview_profile' );
			if ( ! isset( $catalog->fulfilment_profiles()[ $profile ] ) ) {
				$errors[ self::id( 'preview-profile' ) ] = __( 'Choose a fulfilment profile from the list, or "Not known".', 'cetech-woocommerce-delivery-engine' );
			}
		}
		if ( [] !== $errors || null === $at || null === $option ) {
			return [ 'query' => null, 'errors' => $errors ];
		}

		return [ 'query' => new PromiseRulePreviewQuery( $at, $option, $area, $profile, $this->timezone ), 'errors' => [] ];
	}

	/**
	 * The "Apply these rules to" choice: at least one active Delivery Option for delivery.
	 *
	 * @return array{ids: ?list<int>, errors: array<string, string>}
	 */
	public function validate_setup( PromiseRulesCatalog $catalog ): array {
		$ids = [];
		foreach ( $this->setup_options as $option ) {
			$id = self::positive( $option );
			if ( null === $id || ! isset( $catalog->delivery_options()[ $id ] ) ) {
				return [ 'ids' => null, 'errors' => [ self::id( 'setup' ) => __( 'Choose Delivery Options from the list only.', 'cetech-woocommerce-delivery-engine' ) ] ];
			}
			$ids[ $id ] = $id;
		}
		if ( [] === $ids ) {
			return [ 'ids' => null, 'errors' => [ self::id( 'setup' ) => __( 'Choose at least one Delivery Option. Rules apply only to the Delivery Options ticked here.', 'cetech-woocommerce-delivery-engine' ) ] ];
		}
		sort( $ids, SORT_NUMERIC );

		return [ 'ids' => array_values( $ids ), 'errors' => [] ];
	}

	/** @return list<string> */
	public function setup_options(): array {
		return $this->setup_options;
	}

	/**
	 * A publish or retire reason, kept with the version history.
	 *
	 * @return array<string, string>
	 */
	public function validate_reason( string $field_id ): array {
		$reason = $this->value( 'reason' );
		if ( '' === $reason ) {
			return [ $field_id => __( 'Enter a reason. It is kept with the version history.', 'cetech-woocommerce-delivery-engine' ) ];
		}
		if ( ! self::plain( $reason, self::REASON_LENGTH ) ) {
			/* translators: %d: maximum number of characters. */
			return [ $field_id => sprintf( __( 'Keep the reason under %d characters, without angle brackets.', 'cetech-woocommerce-delivery-engine' ), self::REASON_LENGTH ) ];
		}

		return [];
	}

	public static function day_label( string $day ): string {
		return match ( $day ) {
			'mon'   => __( 'Monday', 'cetech-woocommerce-delivery-engine' ),
			'tue'   => __( 'Tuesday', 'cetech-woocommerce-delivery-engine' ),
			'wed'   => __( 'Wednesday', 'cetech-woocommerce-delivery-engine' ),
			'thu'   => __( 'Thursday', 'cetech-woocommerce-delivery-engine' ),
			'fri'   => __( 'Friday', 'cetech-woocommerce-delivery-engine' ),
			'sat'   => __( 'Saturday', 'cetech-woocommerce-delivery-engine' ),
			'sun'   => __( 'Sunday', 'cetech-woocommerce-delivery-engine' ),
			default => $day,
		};
	}

	/**
	 * @param array<string, string> $errors
	 * @return list<PromiseRuleClosure>
	 */
	private function validate_closures( array &$errors ): array {
		$closures = [];
		$days     = 0;
		if ( $this->too_many_closures ) {
			/* translators: %d: maximum number of rows. */
			$errors[ self::id( 'closure-first-0' ) ] = sprintf( __( 'Enter at most %d holidays and closures.', 'cetech-woocommerce-delivery-engine' ), self::MAX_ROWS );
		}
		foreach ( $this->closure_rows() as $index => $row ) {
			if ( self::blank_closure( $row ) ) {
				continue;
			}
			$first = $row['first'];
			$last  = '' === $row['last'] ? $first : $row['last'];
			if ( ! PromiseRuleClosure::is_date( $first ) ) {
				$errors[ self::id( 'closure-first-' . $index ) ] = __( 'Enter the first closed day as a real date.', 'cetech-woocommerce-delivery-engine' );
				continue;
			}
			if ( ! PromiseRuleClosure::is_date( $last ) ) {
				$errors[ self::id( 'closure-last-' . $index ) ] = __( 'Enter the last closed day as a real date, or leave it blank for a one-day closure.', 'cetech-woocommerce-delivery-engine' );
				continue;
			}
			if ( $last < $first ) {
				$errors[ self::id( 'closure-last-' . $index ) ] = __( 'The last closed day cannot be before the first closed day.', 'cetech-woocommerce-delivery-engine' );
				continue;
			}
			if ( ! self::plain( $row['note'], self::NOTE_LENGTH, true ) ) {
				/* translators: %d: maximum number of characters. */
				$errors[ self::id( 'closure-note-' . $index ) ] = sprintf( __( 'Keep the note under %d characters, without angle brackets.', 'cetech-woocommerce-delivery-engine' ), self::NOTE_LENGTH );
				continue;
			}
			$closure = new PromiseRuleClosure( $first, $last, $row['note'] );
			foreach ( $closures as $earlier ) {
				if ( $closure->overlaps( $earlier ) ) {
					$errors[ self::id( 'closure-first-' . $index ) ] = __( 'This closure overlaps another closure. Combine them into one entry.', 'cetech-woocommerce-delivery-engine' );
					continue 2;
				}
			}
			$days += $closure->day_count();
			if ( $days > self::MAX_CLOSED_DAYS ) {
				/* translators: %d: maximum number of closed days. */
				$errors[ self::id( 'closure-last-' . $index ) ] = sprintf( __( 'Holidays and closures can cover at most %d days in one rule.', 'cetech-woocommerce-delivery-engine' ), self::MAX_CLOSED_DAYS );
				continue;
			}
			$closures[] = $closure;
		}
		usort( $closures, static fn ( PromiseRuleClosure $a, PromiseRuleClosure $b ): int => strcmp( $a->first_day, $b->first_day ) );

		return $closures;
	}

	/**
	 * The default lead time: required, for any Delivery Area and any fulfilment profile.
	 *
	 * @param array<string, string> $errors
	 */
	private function validate_default_lead_time( array &$errors ): ?PromiseRuleLeadTime {
		$min = self::days( $this->value( 'lead_default_min' ) );
		$max = self::days( $this->value( 'lead_default_max' ) );
		if ( null === $min ) {
			/* translators: %d: maximum number of days. */
			$errors[ self::id( 'lead-default-min' ) ] = sprintf( __( 'Enter the default minimum as a whole number of days from 0 to %d.', 'cetech-woocommerce-delivery-engine' ), self::MAX_LEAD_DAYS );
		}
		if ( null === $max ) {
			/* translators: %d: maximum number of days. */
			$errors[ self::id( 'lead-default-max' ) ] = sprintf( __( 'Enter the default maximum as a whole number of days from 0 to %d.', 'cetech-woocommerce-delivery-engine' ), self::MAX_LEAD_DAYS );
		}
		if ( null === $min || null === $max ) {
			return null;
		}
		if ( $min > $max ) {
			$errors[ self::id( 'lead-default-max' ) ] = __( 'The default maximum cannot be less than the default minimum.', 'cetech-woocommerce-delivery-engine' );

			return null;
		}

		return new PromiseRuleLeadTime( null, null, $min, $max );
	}

	/**
	 * Optional variants: each names a Delivery Area, a fulfilment profile or both.
	 *
	 * @param array<string, string> $errors
	 * @return list<PromiseRuleLeadTime>
	 */
	private function validate_lead_time_variants( PromiseRulesCatalog $catalog, array &$errors ): array {
		$variants = [];
		$seen     = [];
		if ( $this->too_many_lead_times ) {
			/* translators: %d: maximum number of rows. */
			$errors[ self::id( 'lead-area-0' ) ] = sprintf( __( 'Enter at most %d lead-time variants.', 'cetech-woocommerce-delivery-engine' ), self::MAX_ROWS );
		}
		foreach ( $this->lead_time_rows() as $index => $row ) {
			if ( self::blank_lead_time( $row ) ) {
				continue;
			}
			$area = null;
			if ( self::ANY !== $row['area'] ) {
				$area = self::positive( $row['area'] );
				if ( null === $area || ! isset( $catalog->delivery_areas()[ $area ] ) ) {
					$errors[ self::id( 'lead-area-' . $index ) ] = __( 'Choose a Delivery Area from the list, or "Any Delivery Area".', 'cetech-woocommerce-delivery-engine' );
					continue;
				}
			}
			$profile = null;
			if ( self::ANY !== $row['profile'] ) {
				$profile = $row['profile'];
				if ( ! isset( $catalog->fulfilment_profiles()[ $profile ] ) ) {
					$errors[ self::id( 'lead-profile-' . $index ) ] = __( 'Choose a fulfilment profile from the list, or "Any fulfilment profile".', 'cetech-woocommerce-delivery-engine' );
					continue;
				}
			}
			if ( null === $area && null === $profile ) {
				$errors[ self::id( 'lead-area-' . $index ) ] = __( 'Choose a Delivery Area, a fulfilment profile or both for this variant. The default lead time already covers everything else.', 'cetech-woocommerce-delivery-engine' );
				continue;
			}
			$min = self::days( $row['min'] );
			$max = self::days( $row['max'] );
			if ( null === $min ) {
				/* translators: %d: maximum number of days. */
				$errors[ self::id( 'lead-min-' . $index ) ] = sprintf( __( 'Enter the minimum as a whole number of days from 0 to %d.', 'cetech-woocommerce-delivery-engine' ), self::MAX_LEAD_DAYS );
			}
			if ( null === $max ) {
				/* translators: %d: maximum number of days. */
				$errors[ self::id( 'lead-max-' . $index ) ] = sprintf( __( 'Enter the maximum as a whole number of days from 0 to %d.', 'cetech-woocommerce-delivery-engine' ), self::MAX_LEAD_DAYS );
			}
			if ( null === $min || null === $max ) {
				continue;
			}
			if ( $min > $max ) {
				$errors[ self::id( 'lead-max-' . $index ) ] = __( 'The maximum cannot be less than the minimum.', 'cetech-woocommerce-delivery-engine' );
				continue;
			}
			$variant = new PromiseRuleLeadTime( $area, $profile, $min, $max );
			if ( isset( $seen[ $variant->match_key() ] ) ) {
				$errors[ self::id( 'lead-area-' . $index ) ] = __( 'Another variant already covers this Delivery Area and fulfilment profile. Keep one of them.', 'cetech-woocommerce-delivery-engine' );
				continue;
			}
			$seen[ $variant->match_key() ] = true;
			$variants[]                    = $variant;
		}

		return $variants;
	}

	/**
	 * Validate a `<prefix>_date` and `<prefix>_time` pair.
	 *
	 * @param array<string, string> $errors
	 */
	private function validate_moment( string $prefix, bool $required, array &$errors ): ?string {
		$date = $this->value( $prefix . '_date' );
		$time = $this->value( $prefix . '_time' );
		if ( '' === $date && '' === $time && ! $required ) {
			return null;
		}
		$ok = true;
		if ( ! PromiseRuleClosure::is_date( $date ) ) {
			$errors[ self::id( $prefix . '-date' ) ] = match ( $prefix ) {
				'from'    => __( 'Enter the date this version starts.', 'cetech-woocommerce-delivery-engine' ),
				'until'   => __( 'Enter the date this version ends, or leave both end fields blank for no end.', 'cetech-woocommerce-delivery-engine' ),
				default   => __( 'Enter the date the test order is placed.', 'cetech-woocommerce-delivery-engine' ),
			};
			$ok = false;
		}
		if ( ! PromiseRuleDraft::is_time( $time ) ) {
			$errors[ self::id( $prefix . '-time' ) ] = match ( $prefix ) {
				'from'    => __( 'Enter the time this version starts, as hours and minutes in 24-hour time.', 'cetech-woocommerce-delivery-engine' ),
				'until'   => __( 'Enter the time this version ends, as hours and minutes in 24-hour time.', 'cetech-woocommerce-delivery-engine' ),
				default   => __( 'Enter the time the test order is placed, as hours and minutes in 24-hour time.', 'cetech-woocommerce-delivery-engine' ),
			};
			$ok = false;
		}

		return $ok ? $date . ' ' . $time : null;
	}

	/**
	 * @param array<mixed>          $post
	 * @param array<string, string> $fields Row key => posted list name.
	 * @return list<array<string, string>>
	 */
	private static function rows( array $post, array $fields ): array {
		$count = 0;
		foreach ( $fields as $name ) {
			if ( is_array( $post[ $name ] ?? null ) ) {
				$count = max( $count, count( $post[ $name ] ) );
			}
		}
		$count = min( $count, self::MAX_ROWS + 1 );
		$rows  = [];
		for ( $index = 0; $index < $count; ++$index ) {
			$row = [];
			foreach ( $fields as $key => $name ) {
				$list        = is_array( $post[ $name ] ?? null ) ? array_values( $post[ $name ] ) : [];
				$row[ $key ] = self::text( $list[ $index ] ?? '' );
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * @param list<array<string, string>> $rows
	 * @param array<string, string>       $empty
	 * @return list<array<string, string>>
	 */
	private static function pad( array $rows, int $blank, array $empty ): array {
		$target = max( 1, count( $rows ) + max( 0, $blank ) );
		while ( count( $rows ) < min( $target, self::MAX_ROWS ) ) {
			$rows[] = $empty;
		}

		return $rows;
	}

	/** @param array{first: string, last: string, note: string} $row */
	private static function blank_closure( array $row ): bool {
		return '' === $row['first'] && '' === $row['last'] && '' === $row['note'];
	}

	/** @param array{area: string, profile: string, min: string, max: string} $row */
	private static function blank_lead_time( array $row ): bool {
		return '' === $row['min'] && '' === $row['max'] && in_array( $row['area'], [ '', self::ANY ], true ) && in_array( $row['profile'], [ '', self::ANY ], true );
	}

	private static function text( mixed $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 1024 ) {
			return '';
		}
		$value = function_exists( 'wp_unslash' ) ? (string) wp_unslash( $value ) : $value;

		return trim( $value );
	}

	private static function plain( string $value, int $length, bool $optional = false ): bool {
		if ( '' === $value ) {
			return $optional;
		}

		return mb_strlen( $value ) <= $length && 1 !== preg_match( '/[<>\x00-\x1F\x7F]/u', $value ) && 1 === preg_match( '//u', $value );
	}

	private static function positive( string $value ): ?int {
		return 1 === preg_match( '/\A[1-9][0-9]{0,17}\z/D', $value ) ? (int) $value : null;
	}

	private static function days( string $value ): ?int {
		if ( 1 !== preg_match( '/\A(?:0|[1-9][0-9]{0,3})\z/D', $value ) ) {
			return null;
		}
		$days = (int) $value;

		return $days <= self::MAX_LEAD_DAYS ? $days : null;
	}
}
