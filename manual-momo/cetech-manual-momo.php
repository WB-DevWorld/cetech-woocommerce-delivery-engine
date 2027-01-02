<?php
/**
 * Plugin Name:       CETECH Manual MoMo
 * Description:       A WooCommerce payment method for Mobile Money sent by hand. The customer pays from their own phone and sends the transaction ID; chosen staff check the wallet, then confirm or reject.
 * Version:           0.1.5
 * Requires at least: 6.8
 * Requires PHP:      8.3
 * Requires Plugins:  woocommerce
 * WC requires at least: 10.0
 * WC tested up to:   11.4.1
 * Author:            CETECH
 * Text Domain:       cetech-manual-momo
 */

declare(strict_types=1);

namespace CetechManualMomo;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.1.5';
const FILE    = __FILE__;

foreach ( [ 'Rules', 'Payments', 'Picture', 'Flow', 'KeptCart', 'CustomerPage', 'StaffPage', 'Privacy' ] as $file ) {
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
		if ( ! class_exists( \WC_Payment_Gateway::class ) ) {
			return;
		}
		require_once __DIR__ . '/src/Gateway.php';
		add_filter( 'woocommerce_payment_gateways', static fn( array $gateways ): array => [ ...$gateways, Gateway::class ] );
		add_filter( 'pre_update_option_' . Gateway::SETTINGS, [ Gateway::class, 'keep_wallet_for_administrators' ], 10, 2 );
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ): void {
				require_once __DIR__ . '/src/BlocksMethod.php';
				$registry->register( new BlocksMethod() );
			}
		);
		Payments::install();
		Flow::hooks();
		KeptCart::hooks();
		CustomerPage::hooks();
		StaffPage::hooks();
		Privacy::hooks();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command(
				'cetech-momo clean',
				static fn() => \WP_CLI::success( Payments::delete_without_order() . ' payments without an order deleted.' ),
				[ 'shortdesc' => 'Deletes the MoMo payments of orders that no longer exist.' ]
			);
		}
	},
	20
);

register_activation_hook( __FILE__, [ Flow::class, 'plan_sweep' ] );
register_deactivation_hook( __FILE__, [ Flow::class, 'stop' ] );
