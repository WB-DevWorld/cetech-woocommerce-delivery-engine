<?php
/**
 * Boots the plugin on an admin page and prints the texts it wanted translated while booting.
 * WordPress has no translations before init and logs a notice when a plugin asks for one.
 *
 * Usage: [CETECH_DE_DISABLE_WC_STUB=1] php boot-early-texts.php
 */

declare(strict_types=1);

$GLOBALS['cetech_de_asked_texts'] = [];

function __( string $text, string $domain = 'default' ): string {
	$GLOBALS['cetech_de_asked_texts'][] = $text;

	return $text;
}

function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
	return __( 1 === $number ? $single : $plural, $domain );
}

function _x( string $text, string $context, string $domain = 'default' ): string {
	return __( $text, $domain );
}

function is_admin(): bool {
	return true;
}

require_once dirname( __DIR__, 3 ) . '/tests/bootstrap.php';

if ( ! function_exists( 'wp_doing_ajax' ) ) {
	function wp_doing_ajax(): bool {
		return false;
	}
}

if ( ! function_exists( 'add_shortcode' ) ) {
	function add_shortcode( string $tag, callable $callback ): void {
	}
}

CetechDeliveryEngine\Tests\Integration\LifecycleHarness::reset();
CetechDeliveryEngine\Bootstrap\Activator::activate();
CetechDeliveryEngine\Tests\Integration\LifecycleHarness::reset_plugin_singleton();
$GLOBALS['cetech_de_asked_texts'] = [];

$plugin = CetechDeliveryEngine\Bootstrap\Plugin::instance();
$plugin->boot();
$texts = $GLOBALS['cetech_de_asked_texts'];

$notices = ( new ReflectionProperty( CetechDeliveryEngine\Core\AdminNoticeManager::class, 'notices' ) )->getValue(
	$plugin->container()->get( CetechDeliveryEngine\Core\AdminNoticeManager::class )
);

echo json_encode(
	[
		'woocommerce' => class_exists( 'WooCommerce', false ),
		'early_texts' => $texts,
		'notices'     => array_map( static fn ( $notice ): string => $notice->message(), $notices ),
	],
	JSON_THROW_ON_ERROR
);
