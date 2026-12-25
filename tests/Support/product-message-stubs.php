<?php

declare(strict_types=1);

if ( ! function_exists( 'get_ancestors' ) ) {
	/** @return list<int> */
	function get_ancestors( int $id, string $type = '', string $resource_type = '' ): array {
		return $GLOBALS['cetech_de_test_ancestors'][ $id ] ?? [];
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( int $id, string $key = '', bool $single = false ): mixed {
		return $GLOBALS['cetech_de_test_post_meta'][ $id ][ $key ] ?? '';
	}
}
