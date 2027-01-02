<?php

declare(strict_types=1);

namespace CetechShopAccounts;

/** When an account is warned and when it is deleted. Dates only: no WordPress, no database. */
final class Rule {

	public const WARN_DAYS = 30;

	private const DAY = 86400;

	/** The day on which the account has been unused for the whole period. */
	public static function due( int $last_used, int $number, string $unit ): int {
		return (int) strtotime( "+$number $unit", $last_used );
	}

	/** The day named in a warning that is sent now: never sooner than the full warning time. */
	public static function deletion_day( int $due, int $now ): int {
		return max( $due, $now + self::WARN_DAYS * self::DAY );
	}

	/**
	 * What to do with an account today.
	 *
	 * A warning counts only for the visit it was about. Whoever came back gets a new one.
	 *
	 * @param array{last_used?: int, delete_on?: int} $warning The warning that was sent, or nothing.
	 * @return 'keep'|'warn'|'wait'|'delete'
	 */
	public static function action( int $last_used, int $due, array $warning, int $now ): string {
		if ( $last_used <= 0 || $now < $due - self::WARN_DAYS * self::DAY ) {
			return 'keep';
		}
		if ( ( $warning['last_used'] ?? 0 ) !== $last_used || ( $warning['delete_on'] ?? 0 ) <= 0 ) {
			return 'warn';
		}
		return $now >= $due && $now >= $warning['delete_on'] ? 'delete' : 'wait';
	}
}
