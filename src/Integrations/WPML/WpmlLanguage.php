<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\WPML;

use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;

/**
 * Connects the plugin to WPML through WPML's public hooks only (https://wpml.org/documentation/support/wpml-coding-api/wpml-hooks-reference/).
 *
 * WPML is checked when a text or id is asked for, not at start-up. In a shop without WPML every
 * method gives back what it was given.
 */
final class WpmlLanguage {

	/** The group these texts are listed under in WPML's String Translation. */
	public const DOMAIN = 'CETECH Delivery Engine';

	/** Name of the language in the plugin's own background requests. */
	public const REQUEST_KEY = 'cetech_de_lang';

	/** @var array<string, int> */
	private array $ids = [];

	public function register(): void {
		add_filter( StorefrontLanguage::TEXT_FILTER, [ $this, 'translate' ], 10, 2 );
		add_filter( StorefrontLanguage::SETTINGS_ID_FILTER, [ $this, 'original_id' ], 10, 2 );
		add_filter( StorefrontLanguage::CATEGORY_IDS_FILTER, [ $this, 'default_language_categories' ] );
		add_filter( StorefrontLanguage::AJAX_URL_FILTER, [ $this, 'ajax_url' ] );
		// Before the texts are loaded on init 0, and before the cart is.
		add_action( 'init', [ $this, 'use_request_language' ], -10 );
	}

	public static function is_active(): bool {
		return defined( 'ICL_SITEPRESS_VERSION' );
	}

	/** Texts can only be translated with WPML's String Translation add-on. */
	public static function translates_texts(): bool {
		return self::is_active() && defined( 'WPML_ST_VERSION' );
	}

	public function translate( mixed $text, mixed $name ): mixed {
		return is_string( $text ) && is_string( $name ) && self::translates_texts()
			? apply_filters( 'wpml_translate_single_string', $text, self::DOMAIN, $name )
			: $text;
	}

	/** The product a translation was made from, or the product itself. */
	public function original_id( mixed $id, mixed $target_type ): mixed {
		if ( ! is_int( $id ) || ! is_string( $target_type ) || ! self::is_active() ) {
			return $id;
		}
		$key = $target_type . ':' . $id;
		if ( ! isset( $this->ids[ $key ] ) ) {
			$original            = apply_filters( 'wpml_original_element_id', null, $id, 'variation' === $target_type ? 'post_product_variation' : 'post_product' );
			$this->ids[ $key ] = is_numeric( $original ) && (int) $original > 0 ? (int) $original : $id;
		}

		return $this->ids[ $key ];
	}

	/** WPML can answer with the category ids of the shopper's language. Rules are saved for the default language. */
	public function default_language_categories( mixed $ids ): mixed {
		$default = is_array( $ids ) && self::is_active() ? self::default_language() : null;
		if ( null === $default ) {
			return $ids;
		}
		$mapped = array_map( static fn ( mixed $id ): int => (int) apply_filters( 'wpml_object_id', (int) $id, 'product_cat', true, $default ), $ids );
		$mapped = array_values( array_unique( $mapped ) );
		sort( $mapped, SORT_NUMERIC );

		return $mapped;
	}

	public function ajax_url( mixed $url ): mixed {
		$language = is_string( $url ) && self::is_active() ? self::code( apply_filters( 'wpml_current_language', null ) ) : null;

		return null === $language ? $url : add_query_arg( self::REQUEST_KEY, $language, $url );
	}

	/** Answers the plugin's own background requests in the language of the page that asked. */
	public function use_request_language(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- chooses a display language only.
		$action   = $_REQUEST['action'] ?? null;
		$language = self::code( $_GET[ self::REQUEST_KEY ] ?? null );
		// phpcs:enable
		if ( null === $language || ! is_string( $action ) || ! str_starts_with( $action, 'cetech_de_' ) || ! self::is_active() || ! wp_doing_ajax() ) {
			return;
		}
		$languages = apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] );
		if ( is_array( $languages ) && isset( $languages[ $language ] ) ) {
			// The request ends with its answer, so the language is not switched back.
			do_action( 'wpml_switch_language', $language );
		}
	}

	public static function default_language(): ?string {
		return self::code( apply_filters( 'wpml_default_language', null ) );
	}

	private static function code( mixed $language ): ?string {
		return is_string( $language ) && 1 === preg_match( '/\A[a-z]{2,3}(-[a-z0-9]{2,8})*\z/i', $language ) ? $language : null;
	}
}
