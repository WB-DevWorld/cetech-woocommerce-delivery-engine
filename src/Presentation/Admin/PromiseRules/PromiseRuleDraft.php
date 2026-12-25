<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * A complete, validated guided promise rule as staff entered it.
 *
 * Every figure comes from staff; nothing is defaulted. Times are wall-clock times in `$timezone`,
 * the WordPress site time zone when the rule was edited. The gateway turns this into engine
 * versions; the screen never stores it anywhere itself.
 */
final readonly class PromiseRuleDraft {

	public const WEEKDAYS = [ 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ];

	public const UNIT_WORKING_DAYS  = 'working_days';
	public const UNIT_CALENDAR_DAYS = 'calendar_days';
	/** Every day counts, also for the cut-off, but the delivery itself waits for a working day. */
	public const UNIT_DELIVERY_DAYS = 'delivery_days';
	public const UNITS              = [ self::UNIT_WORKING_DAYS, self::UNIT_DELIVERY_DAYS, self::UNIT_CALENDAR_DAYS ];

	/**
	 * @param list<string>               $working_days    Weekday codes in week order.
	 * @param array<string, string>      $cutoffs         Weekday code => `H:i` for working days that have a cut-off.
	 * @param list<PromiseRuleClosure>   $closures        Dated closures, earliest first.
	 * @param PromiseRuleLeadTime        $default_lead_time  Applies to any Delivery Area and fulfilment profile without a variant.
	 * @param list<PromiseRuleLeadTime>  $lead_time_variants Optional; each names a Delivery Area, a fulfilment profile or both.
	 * @param string                     $effective_from  `Y-m-d H:i` in `$timezone`.
	 * @param string|null                $effective_until `Y-m-d H:i` in `$timezone`, or null for no end.
	 */
	public function __construct(
		public string $name,
		public PromiseRuleScope $scope,
		public array $working_days,
		public array $cutoffs,
		public array $closures,
		public string $day_unit,
		public PromiseRuleLeadTime $default_lead_time,
		public array $lead_time_variants,
		public string $effective_from,
		public ?string $effective_until,
		public string $timezone
	) {
		if ( '' === trim( $name ) || [] === $working_days || ! in_array( $day_unit, self::UNITS, true ) ) {
			throw new \InvalidArgumentException( 'An incomplete promise rule cannot be built.' );
		}
		foreach ( $working_days as $day ) {
			if ( ! in_array( $day, self::WEEKDAYS, true ) ) {
				throw new \InvalidArgumentException( 'Unknown working day.' );
			}
		}
		foreach ( $cutoffs as $day => $time ) {
			if ( ! in_array( $day, $working_days, true ) || ! self::is_time( $time ) ) {
				throw new \InvalidArgumentException( 'A cut-off needs a working day and a 24-hour time.' );
			}
		}
		foreach ( $closures as $closure ) {
			if ( ! $closure instanceof PromiseRuleClosure ) {
				throw new \InvalidArgumentException( 'Invalid closure.' );
			}
		}
		if ( ! $default_lead_time->is_default() ) {
			throw new \InvalidArgumentException( 'The default lead time covers any area and any profile.' );
		}
		$seen = [];
		foreach ( $lead_time_variants as $variant ) {
			if ( ! $variant instanceof PromiseRuleLeadTime || $variant->is_default() || isset( $seen[ $variant->match_key() ] ) ) {
				throw new \InvalidArgumentException( 'Each lead-time variant needs its own Delivery Area, fulfilment profile or both.' );
			}
			$seen[ $variant->match_key() ] = true;
		}
		if ( ! self::is_local_datetime( $effective_from ) || ( null !== $effective_until && ( ! self::is_local_datetime( $effective_until ) || $effective_until <= $effective_from ) ) ) {
			throw new \InvalidArgumentException( 'Effective dates must be ordered local date-times.' );
		}
		try {
			new \DateTimeZone( $timezone );
		} catch ( \Exception ) {
			throw new \InvalidArgumentException( 'Unknown rule time zone.' );
		}
	}

	public function effective_from_at(): \DateTimeImmutable {
		return self::local( $this->effective_from, $this->timezone );
	}

	public function effective_until_at(): ?\DateTimeImmutable {
		return null === $this->effective_until ? null : self::local( $this->effective_until, $this->timezone );
	}

	/** A 24-hour wall-clock time written as `H:i`, 00:00 to 23:59. */
	public static function is_time( string $value ): bool {
		return 1 === preg_match( '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/D', $value );
	}

	/** `Y-m-d H:i` with a real date and a 24-hour time. */
	public static function is_local_datetime( string $value ): bool {
		$parts = explode( ' ', $value );

		return 2 === count( $parts ) && PromiseRuleClosure::is_date( $parts[0] ) && self::is_time( $parts[1] );
	}

	public static function local( string $value, string $timezone ): \DateTimeImmutable {
		$at = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $value, new \DateTimeZone( $timezone ) );
		if ( false === $at ) {
			throw new \InvalidArgumentException( 'Invalid local date-time.' );
		}

		return $at;
	}
}
