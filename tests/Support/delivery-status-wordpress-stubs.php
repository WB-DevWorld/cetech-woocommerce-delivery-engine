<?php

declare(strict_types=1);

/** WordPress functions used only by the delivery status page and the WhatsApp messages. */

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( string $scheme = 'auth' ): string {
		return str_repeat( $scheme . '-test-salt', 4 );
	}
}

if ( ! function_exists( 'get_post_status' ) ) {
	function get_post_status( $post = null ) {
		return $GLOBALS['cetech_de_test_page_status'][ (int) $post ] ?? false;
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post = 0 ) {
		return 'https://example.test/page-' . (int) $post . '/';
	}
}

if ( ! function_exists( 'is_page' ) ) {
	function is_page( $page = '' ): bool {
		return (int) $page === (int) ( $GLOBALS['cetech_de_test_current_page'] ?? 0 );
	}
}

if ( ! function_exists( 'wp_dropdown_pages' ) ) {
	function wp_dropdown_pages( $args = '' ) {
		echo '<select name="' . esc_attr( (string) $args['name'] ) . '"></select>';
	}
}
