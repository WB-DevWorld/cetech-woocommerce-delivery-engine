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

if ( ! function_exists( 'doing_filter' ) ) {
	/** WordPress keeps the filters being applied in $wp_current_filter. */
	function doing_filter( ?string $hook_name = null ): bool {
		$stack = $GLOBALS['wp_current_filter'] ?? [];

		return null === $hook_name ? [] !== $stack : in_array( $hook_name, $stack, true );
	}
}

if ( ! function_exists( 'do_shortcode' ) ) {
	/** Enough of WordPress's do_shortcode() for the registered test shortcodes (double-quoted attributes). */
	function do_shortcode( string $content, bool $ignore_html = false ): string {
		unset( $ignore_html );
		$tags = array_keys( $GLOBALS['cetech_de_test_shortcodes'] ?? [] );
		if ( [] === $tags ) {
			return $content;
		}
		$pattern = '/\[(' . implode( '|', array_map( static fn ( string $tag ): string => preg_quote( $tag, '/' ), $tags ) ) . ')(?=[\s\]\/])([^\]]*?)\/?\]/';

		return (string) preg_replace_callback(
			$pattern,
			static function ( array $match ): string {
				preg_match_all( '/([A-Za-z_][A-Za-z0-9_-]*)\s*=\s*"([^"]*)"/', (string) $match[2], $pairs, PREG_SET_ORDER );
				$atts = [];
				foreach ( $pairs as $pair ) {
					$atts[ strtolower( $pair[1] ) ] = $pair[2];
				}

				return (string) call_user_func( $GLOBALS['cetech_de_test_shortcodes'][ $match[1] ], [] === $atts ? '' : $atts, null, $match[1] );
			},
			$content
		);
	}
}

if ( ! function_exists( 'get_the_block_template_html' ) ) {
	/** A block theme expands shortcodes typed into its template here, outside any filter. */
	function get_the_block_template_html(): string {
		return do_shortcode( (string) ( $GLOBALS['_wp_current_template_content'] ?? '' ) );
	}
}

if ( ! class_exists( 'WC_Structured_Data', false ) ) {
	/**
	 * WooCommerce's structured data double: the product JSON-LD description is the shortcode-expanded,
	 * tag-stripped short description, else the description (WC_Structured_Data::generate_product_data).
	 */
	class WC_Structured_Data {

		/** @var array<string, string> */
		public array $product = [];

		public function generate_product_data( ?WC_Product $product = null ): void {
			if ( ! $product instanceof WC_Product ) {
				return;
			}
			$short = method_exists( $product, 'get_short_description' ) ? (string) $product->get_short_description() : '';
			$long  = method_exists( $product, 'get_description' ) ? (string) $product->get_description() : '';

			$this->product['description'] = trim( wp_strip_all_tags( do_shortcode( '' !== $short ? $short : $long ) ) );
		}
	}
}

if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( string $field, string $value ): object|false {
		$id = 'email' === $field ? ( $GLOBALS['cetech_de_test_users_by_email'][ $value ] ?? 0 ) : 0;

		return $id > 0 ? (object) [ 'ID' => $id ] : false;
	}
}

if ( ! function_exists( 'metadata_exists' ) ) {
	function metadata_exists( string $type, int $object_id, string $key ): bool {
		return 'user' === $type && isset( $GLOBALS['cetech_de_test_user_meta'][ $object_id ][ $key ] );
	}
}

if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( int $user_id, string $key ): bool {
		if ( ! empty( $GLOBALS['cetech_de_test_user_meta_delete_fails'] ) || ! isset( $GLOBALS['cetech_de_test_user_meta'][ $user_id ][ $key ] ) ) {
			return false;
		}
		unset( $GLOBALS['cetech_de_test_user_meta'][ $user_id ][ $key ] );

		return true;
	}
}
