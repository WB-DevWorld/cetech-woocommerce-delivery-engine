<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Report;

/** Whole days in the shop's time zone, the first and the last included. */
final class ReportPeriod {

	public const MAX_DAYS = 366;

	private function __construct(
		public readonly string $from,
		public readonly string $to,
		private readonly \DateTimeZone $zone
	) {
	}

	/** Null when a day is not a real date, the end is before the start, or the period is longer than MAX_DAYS. */
	public static function between( string $from, string $to, \DateTimeZone $zone ): ?self {
		$first = self::day( $from );
		$last  = self::day( $to );

		if ( null === $first || null === $last || $last < $first || (int) $first->diff( $last )->days >= self::MAX_DAYS ) {
			return null;
		}

		return new self( $from, $to, $zone );
	}

	public static function this_month( \DateTimeImmutable $now ): self {
		return new self( $now->format( 'Y-m-01' ), $now->format( 'Y-m-d' ), $now->getTimezone() );
	}

	/** @return array<string, self> The ready-made choices, keyed by a machine name. */
	public static function choices( \DateTimeImmutable $now ): array {
		$zone  = $now->getTimezone();
		$today = $now->format( 'Y-m-d' );
		$month = $now->modify( 'first day of last month' );

		return [
			'last_7_days'  => new self( $now->modify( '-6 days' )->format( 'Y-m-d' ), $today, $zone ),
			'this_month'   => self::this_month( $now ),
			'last_month'   => new self( $month->format( 'Y-m-01' ), $month->format( 'Y-m-t' ), $zone ),
			'this_year'    => new self( $now->format( 'Y-01-01' ), $today, $zone ),
		];
	}

	/**
	 * What to compare with: the same days of the month before, or of the year before for a period that
	 * starts on 1 January and runs into another month. Otherwise as many days, right before this period.
	 */
	public function before(): self {
		$utc   = new \DateTimeZone( 'UTC' );
		$first = new \DateTimeImmutable( $this->from, $utc );
		$last  = new \DateTimeImmutable( $this->to, $utc );
		$month = $first->format( 'Y-m' ) === $last->format( 'Y-m' );

		if ( '01' === $first->format( 'd' ) && ( $month || ( '01' === $first->format( 'm' ) && $first->format( 'Y' ) === $last->format( 'Y' ) ) ) ) {
			$start = $first->modify( $month ? '-1 month' : '-1 year' );
			$end   = $last->modify( 'first day of this month' )->modify( $month ? '-1 month' : '-1 year' );
			// A whole month is compared with a whole month, whatever its length.
			$day = $last->format( 'd' ) === $last->format( 't' ) ? (int) $end->format( 't' ) : min( (int) $last->format( 'd' ), (int) $end->format( 't' ) );

			return new self( $start->format( 'Y-m-d' ), $end->format( 'Y-m-' ) . sprintf( '%02d', $day ), $this->zone );
		}

		$days = (int) $first->diff( $last )->days + 1;

		return new self( $first->modify( "-{$days} days" )->format( 'Y-m-d' ), $first->modify( '-1 day' )->format( 'Y-m-d' ), $this->zone );
	}

	public function starts_utc(): string {
		return self::utc( $this->from, $this->zone );
	}

	/** The first moment after the period. */
	public function ends_utc(): string {
		return self::utc( ( new \DateTimeImmutable( $this->to, new \DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d' ), $this->zone );
	}

	/** The shop's calendar day of a stored UTC time, or null when there is none. */
	public function day_of( ?string $utc ): ?string {
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', substr( (string) $utc, 0, 19 ), new \DateTimeZone( 'UTC' ) );

		return false === $time || (int) $time->format( 'Y' ) < 1 ? null : $time->setTimezone( $this->zone )->format( 'Y-m-d' );
	}

	private static function utc( string $day, \DateTimeZone $zone ): string {
		return ( new \DateTimeImmutable( $day . ' 00:00:00', $zone ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private static function day( string $day ): ?\DateTimeImmutable {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new \DateTimeZone( 'UTC' ) );

		return false !== $date && $date->format( 'Y-m-d' ) === $day ? $date : null;
	}
}
