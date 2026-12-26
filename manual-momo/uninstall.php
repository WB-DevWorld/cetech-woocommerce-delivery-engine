<?php
/**
 * Removes the settings. The table of payments stays: it is the shop's record of who confirmed which
 * money, and orders point to it. Drop {prefix}cetech_momo_payments by hand when it isn't needed.
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_cetech_momo_settings' );
foreach ( get_users( [ 'capability' => 'confirm_cetech_momo' ] ) as $user ) {
	$user->remove_cap( 'confirm_cetech_momo' );
}
