<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Privacy;

/**
 * How many months the delivery details of a finished order are kept. Nothing is removed by age until
 * an administrator chooses a time: a missing, damaged or unknown value means "keep".
 */
final class DeliveryDetailsRetention {

	public const OPTION_NAME = 'cetech_de_delivery_details_retention_months';

	public const KEEP = 0;

	/** The time CETECH chose for its own shop: 5 years and 3 months. */
	public const FIVE_YEARS_THREE_MONTHS = 63;

	/** @var list<int> */
	public const CHOICES = [ self::KEEP, 6, 12, 24, 36, self::FIVE_YEARS_THREE_MONTHS, 72 ];

	public function months(): int {
		return self::parse( get_option( self::OPTION_NAME, self::KEEP ) ) ?? self::KEEP;
	}

	/** @return bool False when the value is not one of the choices. The saved one then stays. */
	public function save( mixed $raw ): bool {
		$months = self::parse( $raw );
		if ( null === $months ) {
			return false;
		}
		update_option( self::OPTION_NAME, $months, false );

		return true;
	}

	/** Orders last changed before this time are due. Null when nothing is removed by age. */
	public function cutoff( \DateTimeImmutable $now ): ?\DateTimeImmutable {
		$months = $this->months();

		return self::KEEP === $months ? null : $now->modify( "-{$months} months" );
	}

	private static function parse( mixed $raw ): ?int {
		$months = is_int( $raw ) || ( is_string( $raw ) && 1 === preg_match( '/\A[0-9]{1,3}\z/', $raw ) ) ? (int) $raw : null;

		return in_array( $months, self::CHOICES, true ) ? $months : null;
	}
}
