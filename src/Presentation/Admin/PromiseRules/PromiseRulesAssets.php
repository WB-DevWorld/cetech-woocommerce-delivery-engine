<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Presentation\Admin\PromiseConfigurationPage;

/**
 * Styles and progressive-enhancement script for the guided promise-rules screen, loaded only on
 * the Delivery promises page. The screen works without the script.
 */
final class PromiseRulesAssets {

	public const HANDLE = 'cetech-de-promise-rules';

	private static bool $registered = false;

	/** Hook the loader once; called from the page's admin_init handler. */
	public static function register(): void {
		if ( self::$registered || ! function_exists( 'add_action' ) ) {
			return;
		}
		self::$registered = true;
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_for_hook' ] );
	}

	public static function enqueue_for_hook( string $hook_suffix = '' ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? $_GET['page'] : '';
		if ( PromiseConfigurationPage::SLUG === $page || str_ends_with( $hook_suffix, '_' . PromiseConfigurationPage::SLUG ) ) {
			self::enqueue();
		}
	}

	/** Idempotent: WordPress ignores a second enqueue of the same handle. */
	public static function enqueue(): void {
		if ( ! defined( 'CETECH_DE_URL' ) || ! function_exists( 'wp_enqueue_style' ) || ! function_exists( 'wp_enqueue_script' ) ) {
			return;
		}
		$version = defined( 'CETECH_DE_VERSION' ) ? (string) CETECH_DE_VERSION : '1';
		wp_enqueue_style( self::HANDLE, CETECH_DE_URL . 'assets/admin/promise-rules.css', [], $version );
		wp_enqueue_script( self::HANDLE, CETECH_DE_URL . 'assets/admin/promise-rules.js', [], $version, true );
	}
}
