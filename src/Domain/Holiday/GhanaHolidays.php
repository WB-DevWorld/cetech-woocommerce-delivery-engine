<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Holiday;

/**
 * Ghana's public holidays whose date follows from the year, as a list for staff to start from.
 *
 * Names and days are those of the Ministry of the Interior's list of statutory public holidays for
 * 2026. Left out on purpose, because no rule gives their date: Eid-ul-Fitr, Shaqq Day and
 * Eid-ul-Adha, which are announced each year, and the days the government moves to a Friday or Monday.
 */
final class GhanaHolidays {

	public const COUNTRY = 'GH';

	/** @return array<string, string> Name by date (Y-m-d), earliest first, both ends included. */
	public static function between( string $first, string $last ): array {
		$out = [];
		for ( $year = (int) substr( $first, 0, 4 ); $year <= (int) substr( $last, 0, 4 ); ++$year ) {
			$out += self::of_year( $year );
		}
		ksort( $out, SORT_STRING );

		return array_filter( $out, static fn ( string $date ): bool => $first <= $date && $date <= $last, ARRAY_FILTER_USE_KEY );
	}

	/** @return array<string, string> */
	private static function of_year( int $year ): array {
		$easter = self::easter( $year );

		return [
			"{$year}-01-01"                              => __( 'New Year’s Day', 'cetech-woocommerce-delivery-engine' ),
			"{$year}-01-07"                              => __( 'Constitution Day', 'cetech-woocommerce-delivery-engine' ),
			"{$year}-03-06"                              => __( 'Independence Day', 'cetech-woocommerce-delivery-engine' ),
			$easter->modify( '-2 days' )->format( 'Y-m-d' ) => __( 'Good Friday', 'cetech-woocommerce-delivery-engine' ),
			$easter->modify( '+1 day' )->format( 'Y-m-d' )  => __( 'Easter Monday', 'cetech-woocommerce-delivery-engine' ),
			"{$year}-05-01"                              => __( 'Labour Day', 'cetech-woocommerce-delivery-engine' ),
			"{$year}-07-01"                              => __( 'Republic Day', 'cetech-woocommerce-delivery-engine' ),
			"{$year}-09-21"                              => __( 'Founder’s Day', 'cetech-woocommerce-delivery-engine' ),
			( new \DateTimeImmutable( "first friday of december {$year}", new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d' ) => __( 'Farmer’s Day', 'cetech-woocommerce-delivery-engine' ),
			"{$year}-12-25"                              => __( 'Christmas Day', 'cetech-woocommerce-delivery-engine' ),
			"{$year}-12-26"                              => __( 'Boxing Day', 'cetech-woocommerce-delivery-engine' ),
		];
	}

	/** Easter Sunday of the Gregorian calendar (the anonymous algorithm). PHP's own easter_date() needs an extension. */
	private static function easter( int $year ): \DateTimeImmutable {
		$a = $year % 19;
		$b = intdiv( $year, 100 );
		$c = $year % 100;
		$h = ( 19 * $a + $b - intdiv( $b, 4 ) - intdiv( $b - intdiv( $b + 8, 25 ) + 1, 3 ) + 15 ) % 30;
		$l = ( 32 + 2 * ( $b % 4 ) + 2 * intdiv( $c, 4 ) - $h - $c % 4 ) % 7;
		$m = intdiv( $a + 11 * $h + 22 * $l, 451 );
		$n = $h + $l - 7 * $m + 114;

		return new \DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, intdiv( $n, 31 ), $n % 31 + 1 ), new \DateTimeZone( 'UTC' ) );
	}
}
