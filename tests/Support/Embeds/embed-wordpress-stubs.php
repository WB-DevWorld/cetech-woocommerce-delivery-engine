<?php

declare(strict_types=1);

/**
 * WordPress stubs for the embeds tests (shortcodes, blocks, script state). Only functions no other
 * test or production path probes with function_exists() are defined here.
 */

if ( ! function_exists( 'add_shortcode' ) ) {
	function add_shortcode( string $tag, callable $callback ): void {
		$GLOBALS['cetech_de_test_shortcodes'][ $tag ] = $callback;
	}
}

if ( ! function_exists( 'register_block_type' ) ) {
	/**
	 * @param array<string, mixed> $args
	 */
	function register_block_type( string $block_type, array $args = [] ): bool {
		$GLOBALS['cetech_de_test_block_types'][] = $block_type;

		return true;
	}
}

if ( ! function_exists( 'wp_script_is' ) ) {
	function wp_script_is( string $handle, string $status = 'enqueued' ): bool {
		return in_array( $handle, $GLOBALS['cetech_de_test_enqueued_scripts'] ?? [], true );
	}
}

if ( ! function_exists( 'get_queried_object_id' ) ) {
	function get_queried_object_id(): int {
		return (int) ( $GLOBALS['cetech_de_test_queried_id'] ?? $GLOBALS['cetech_de_test_the_id'] ?? 0 );
	}
}
