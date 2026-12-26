<?php

declare(strict_types=1);

// Loaded only by tests that run in a process of their own.
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( float $number, int $decimals = 0 ): string {
		return number_format( $number, $decimals );
	}
}
if ( ! function_exists( 'wc_get_price_decimals' ) ) {
	function wc_get_price_decimals(): int {
		return 2;
	}
}
if ( ! function_exists( 'wc_get_order_status_name' ) ) {
	function wc_get_order_status_name( string $status ): string {
		return $status;
	}
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( string $format, int $timestamp, DateTimeZone $zone ): string {
		return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $zone )->format( $format );
	}
}
