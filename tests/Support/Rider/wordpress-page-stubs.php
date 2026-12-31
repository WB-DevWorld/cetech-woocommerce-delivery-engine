<?php

declare(strict_types=1);

if ( ! function_exists( 'determine_locale' ) ) {
	function determine_locale(): string {
		return 'en_GB';
	}
}

if ( ! function_exists( 'is_rtl' ) ) {
	function is_rtl(): bool {
		return false;
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( string $format, ?int $timestamp = null, ?DateTimeZone $timezone = null ): string {
		return ( new DateTimeImmutable( '@' . ( $timestamp ?? time() ) ) )->setTimezone( $timezone ?? new DateTimeZone( 'UTC' ) )->format( $format );
	}
}

if ( ! function_exists( 'get_date_from_gmt' ) ) {
	function get_date_from_gmt( string $date, string $format = 'Y-m-d H:i:s' ): string {
		return ( new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) ) )->format( $format );
	}
}

if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency(): string {
		return 'GHS';
	}
}

if ( ! function_exists( 'get_language_attributes' ) ) {
	function get_language_attributes(): string {
		return 'lang="en-GB"';
	}
}

if ( ! function_exists( 'nocache_headers' ) ) {
	function nocache_headers(): void {
	}
}

if ( ! function_exists( 'get_query_var' ) ) {
	function get_query_var( string $name, mixed $default = '' ): mixed {
		return $GLOBALS['cetech_de_test_query_vars'][ $name ] ?? $default;
	}
}
