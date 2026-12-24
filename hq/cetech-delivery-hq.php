<?php
/**
 * Plugin Name:       CETECH Delivery HQ
 * Description:       The central delivery service: one place that decides delivery prices for every shop. Install it only on a site of its own, never on a shop. Switched off until `wp cetech-hq switch on`.
 * Version:           0.2.0
 * Requires at least: 6.5
 * Requires PHP:      8.3
 * Author:            CETECH
 *
 * Needs the CETECH WooCommerce Delivery Engine plugin, whose area and rate classes it uses.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( str_starts_with( $class_name, 'CetechDeliveryHq\\' ) ) {
			$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, 17 ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	}
);

register_activation_hook( __FILE__, [ CetechDeliveryHq\WordPress\Tables::class, 'install' ] );

// After the engine, which boots at 20 and registers its autoloader when its file is read.
add_action( 'plugins_loaded', [ CetechDeliveryHq\WordPress\Bootstrap::class, 'boot' ], 30 );
