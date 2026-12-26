<?php

declare(strict_types=1);

/** WordPress functions used only by the way back to another system. */

if ( ! function_exists( 'remove_query_arg' ) ) {
	function remove_query_arg( $key, $query = false ) {
		return false === $query ? 'https://example.test/wp-admin/admin.php' : $query;
	}
}

if ( ! function_exists( 'wp_doing_ajax' ) ) {
	function wp_doing_ajax(): bool {
		return false;
	}
}
