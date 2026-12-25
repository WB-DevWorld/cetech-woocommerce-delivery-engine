<?php
/**
 * Uninstall handler for CETECH WooCommerce Delivery Engine.
 * Default preserves data and permissions. Exact saved intent removes only
 * temporary managed geography responses, the counted Needs Attention list, the
 * activation notice and role caps. All saved business records and domain tables
 * remain, unless an administrator confirmed a full delete within the last 24
 * hours (Settings, "Delete all Delivery Engine data"). WooCommerce orders
 * always remain.
 * This file must not fatal when WooCommerce is absent.
 * @package CetechDeliveryEngine
 */
declare(strict_types=1);
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }
$intent = get_option( 'cetech_de_delete_data_on_uninstall', 0 );
$full_delete = is_array( get_option( 'cetech_de_full_delete_request', null ) );
if ( 1 !== $intent && '1' !== $intent && ! $full_delete ) { return; }
$helper = __DIR__ . '/src/Bootstrap/DataLifecycleBootstrap.php';
if ( ! is_readable( $helper ) ) { return; }
try {
 require_once $helper;
 if ( ! CetechDeliveryEngine\Bootstrap\DataLifecycleBootstrap::load() ) { return; }
 // A request that ran out, or is not valid, leaves the ordinary choice in force.
 if ( null !== CetechDeliveryEngine\Bootstrap\FullDelete::expires_at() ) { CetechDeliveryEngine\Bootstrap\FullDelete::run(); return; }
 CetechDeliveryEngine\Bootstrap\DataLifecycleUninstallExecutor::run();
} catch ( Throwable ) {
 // An unavailable helper or owner preserves data and the saved request.
}
