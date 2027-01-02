<?php
/**
 * Plugin Name:       CETECH Shop Accounts
 * Description:       Tells customers how long an unused shop account is kept, warns them by email before it is deleted, and never deletes one with an order or return still open. Follows WooCommerce's own setting "Retain inactive accounts".
 * Version:           0.1.1
 * Requires at least: 6.8
 * Requires PHP:      8.3
 * Requires Plugins:  woocommerce
 * WC requires at least: 10.0
 * WC tested up to:   11.4.2
 * Author:            CETECH
 * Text Domain:       cetech-shop-accounts
 */

declare(strict_types=1);

namespace CetechShopAccounts;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.1.1';

foreach ( [ 'Rule', 'Accounts', 'Cleanup', 'Notices' ] as $file ) {
	require_once __DIR__ . "/src/$file.php";
}

add_action(
	'before_woocommerce_init',
	static function (): void {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__ );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__ );
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( \WooCommerce::class ) ) {
			return;
		}
		Cleanup::hooks();
		Notices::hooks();
		add_filter(
			'woocommerce_email_classes',
			static function ( array $emails ): array {
				require_once __DIR__ . '/src/WarningEmail.php';
				$emails[ WarningEmail::KEY ] = new WarningEmail();
				return $emails;
			}
		);
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command(
				'cetech-accounts check',
				static function (): void {
					foreach ( Cleanup::run( true ) as $what => $count ) {
						\WP_CLI::log( "$what: $count" );
					}
				},
				[ 'shortdesc' => 'Counts the accounts that the next daily round would warn, delete or keep. Changes nothing.' ]
			);
		}
	},
	20
);
