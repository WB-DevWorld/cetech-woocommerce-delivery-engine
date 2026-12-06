<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * A dated holiday or closure: every day from the first to the last closed day, inclusive, is not a
 * working day. The note is for staff only and is never shown to customers.
 */
final readonly class PromiseRuleClosure {

	public function __construct(
		public string $first_day,
		public string $last_day,
		public string $note
	) {
		if ( ! self::is_date( $first_day ) || ! self::is_date( $last_day ) || $last_day < $first_day ) {
			throw new \InvalidArgumentException( 'A closure needs real dates in order.' );
		}
	}

	public function day_count(): int {
		$first = new \DateTimeImmutable( $this->first_day, new \DateTimeZone( 'UTC' ) );
		$last  = new \DateTimeImmutable( $this->last_day, new \DateTimeZone( 'UTC' ) );

		return (int) $first->diff( $last )->days + 1;
	}

	public function overlaps( self $other ): bool {
		return $this->first_day <= $other->last_day && $other->first_day <= $this->last_day;
	}

	/** A real calendar day written as `Y-m-d`. */
	public static function is_date( string $value ): bool {
		if ( 1 !== preg_match( '/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/D', $value, $match ) ) {
			return false;
		}

		return checkdate( (int) $match[2], (int) $match[3], (int) $match[1] );
	}
}
