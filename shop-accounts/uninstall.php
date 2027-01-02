<?php
/** Removes the notes on accounts. WooCommerce's own setting stays, and from then on deletes without a warning. */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_metadata( 'user', 0, '_cetech_account_warning', '', true );
delete_metadata( 'user', 0, '_cetech_account_new', '', true );
delete_option( 'woocommerce_cetech_account_warning_settings' );
