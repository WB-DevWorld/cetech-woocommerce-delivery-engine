<?php

declare(strict_types=1);

// Product metadata over $GLOBALS['cetech_de_test_post_meta'], for the fees per country.

require_once __DIR__ . '/product-message-stubs.php';

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( int $id, string $key, mixed $value ): bool {
		$GLOBALS['cetech_de_test_post_meta'][ $id ][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( int $id, string $key ): bool {
		unset( $GLOBALS['cetech_de_test_post_meta'][ $id ][ $key ] );

		return true;
	}
}

if ( ! function_exists( 'metadata_exists' ) ) {
	function metadata_exists( string $type, int $object_id, string $key ): bool {
		return isset( $GLOBALS['cetech_de_test_post_meta'][ $object_id ][ $key ] );
	}
}

if ( ! function_exists( 'wp_get_post_parent_id' ) ) {
	function wp_get_post_parent_id( int $id ): int {
		return $GLOBALS['cetech_de_test_post_parents'][ $id ] ?? 0;
	}
}

if ( ! function_exists( 'wc_get_product_id_by_sku' ) ) {
	function wc_get_product_id_by_sku( string $sku ): int {
		return $GLOBALS['cetech_de_test_skus'][ $sku ] ?? 0;
	}
}
