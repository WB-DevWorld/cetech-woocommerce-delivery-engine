<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Embeds;

use CetechDeliveryEngine\Bootstrap\Module\EmbedsModule;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\Plugin;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryComponentService;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedBlocks;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedOptionsEndpoint;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedShortcodes;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use CetechDeliveryEngine\Presentation\Embeds\ShoppingDestinationEndpoint;
use CetechDeliveryEngine\Presentation\Embeds\ShoppingDestinationPrivacy;
use CetechDeliveryEngine\Presentation\Embeds\ShoppingDestinationStore;
use CetechDeliveryEngine\Presentation\Frontend\ProductDeliverySelectorRenderer;
use CetechDeliveryEngine\Tests\Support\Embeds\EmbedTestKit;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * The embeds module ships off (`enable_delivery_embeds`). Off, it adds only the three shortcode
 * tags (each rendering ''): no block, endpoint, asset or product-page change. On, it wires the rest.
 */
final class EmbedsModuleTest extends TestCase {

	protected function setUp(): void {
		new EmbedTestKit();
		if ( ! defined( 'CETECH_DE_PATH' ) ) {
			define( 'CETECH_DE_PATH', dirname( __DIR__, 3 ) . DIRECTORY_SEPARATOR );
		}
		if ( ! defined( 'CETECH_DE_FILE' ) ) {
			define( 'CETECH_DE_FILE', CETECH_DE_PATH . 'cetech-woocommerce-delivery-engine.php' );
		}
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', CETECH_DE_PATH );
		}
	}

	protected function tearDown(): void {
		EmbedTestKit::tear_down();
		$GLOBALS['cetech_de_test_actions'] = [];
	}

	public function test_services_resolve_through_the_real_plugin_container(): void {
		$container = $this->plugin_container();

		foreach ( [
			ShoppingDestinationStore::class,
			DeliveryComponentService::class,
			DeliveryEmbedShortcodes::class,
			DeliveryEmbedBlocks::class,
			DeliveryEmbedOptionsEndpoint::class,
			ShoppingDestinationEndpoint::class,
		] as $id ) {
			self::assertInstanceOf( $id, $container->get( $id ), $id );
		}
		self::assertFalse( PluginModules::failures( $container )->has( 'delivery_embeds' ) );
	}

	public function test_switch_off_adds_only_the_shortcode_tags_and_leaves_the_product_page_as_before(): void {
		$container = $this->plugin_container();
		$GLOBALS['cetech_de_test_actions'] = [];

		( new EmbedsModule() )->boot( $container );

		self::assertSame( array_keys( EmbedNames::shortcodes() ), array_keys( $GLOBALS['cetech_de_test_shortcodes'] ) );
		self::assertSame( [], $GLOBALS['cetech_de_test_actions'], 'no init, AJAX or asset hooks' );
		self::assertArrayHasKey( ShoppingDestinationPrivacy::ID, apply_filters( 'wp_privacy_personal_data_exporters', [] ), 'a saved destination can still be exported' );
		self::assertArrayHasKey( ShoppingDestinationPrivacy::ID, apply_filters( 'wp_privacy_personal_data_erasers', [] ), 'and erased' );
		self::assertSame( [], $GLOBALS['cetech_de_test_block_types'] );
		self::assertSame( [], $GLOBALS['cetech_de_test_enqueued_scripts'] );
		$renderer = $container->get( ProductDeliverySelectorRenderer::class );
		self::assertNull( self::renderer_property( $renderer, 'placement_guard' ) );
		self::assertFalse( self::renderer_property( $renderer, 'location_withheld' ) );
	}

	public function test_switch_on_wires_blocks_endpoints_and_the_product_page_guard(): void {
		$GLOBALS['cetech_de_test_options']['cetech_de_enable_delivery_embeds'] = 1;
		$container = $this->plugin_container();
		$GLOBALS['cetech_de_test_actions'] = [];

		( new EmbedsModule() )->boot( $container );

		$hooks = array_keys( $GLOBALS['cetech_de_test_actions'] );
		foreach ( [ 'init', 'wp_ajax_' . EmbedNames::OPTIONS_ACTION, 'wp_ajax_nopriv_' . EmbedNames::OPTIONS_ACTION, 'wp_ajax_' . EmbedNames::DESTINATION_ACTION, 'wp_ajax_nopriv_' . EmbedNames::DESTINATION_ACTION, 'wp_ajax_' . EmbedNames::CONTEXT_ACTION, 'wp_ajax_nopriv_' . EmbedNames::CONTEXT_ACTION ] as $hook ) {
			self::assertContains( $hook, $hooks );
		}
		$summary = array_map( static fn ( array $listener ): int => $listener['priority'], $GLOBALS['cetech_de_test_actions']['woocommerce_single_product_summary'] ?? [] );
		self::assertSame( [ EmbedNames::STRUCTURED_DATA_PRIORITY - 1, EmbedNames::STRUCTURED_DATA_PRIORITY + 1 ], $summary, 'shortcodes are suspended around the structured data' );
		$renderer = $container->get( ProductDeliverySelectorRenderer::class );
		self::assertInstanceOf( \Closure::class, self::renderer_property( $renderer, 'placement_guard' ) );
		self::assertFalse( self::renderer_property( $renderer, 'location_withheld' ), 'the product-page hooks keep their M2 rendering' );
	}

	public function test_blocks_directory_points_at_the_shipped_assets(): void {
		$blocks = $this->plugin_container()->get( DeliveryEmbedBlocks::class );

		self::assertDirectoryExists( $blocks->block_dir( EmbedNames::BLOCK_SELECTOR ) );
		self::assertFileExists( $blocks->block_dir( EmbedNames::BLOCK_DESTINATION ) . '/block.json' );
	}

	private function plugin_container(): ServiceContainer {
		$reflection = new ReflectionClass( Plugin::class );
		$plugin     = $reflection->newInstanceWithoutConstructor();
		$property   = $reflection->getProperty( 'container' );
		if ( \PHP_VERSION_ID < 80500 ) {
			$property->setAccessible( true );
		}
		$property->setValue( $plugin, new ServiceContainer() );
		$register = $reflection->getMethod( 'register_services' );
		if ( \PHP_VERSION_ID < 80500 ) {
			$register->setAccessible( true );
		}
		$register->invoke( $plugin );

		return $property->getValue( $plugin );
	}

	private static function renderer_property( ProductDeliverySelectorRenderer $renderer, string $name ): mixed {
		$property = new ReflectionProperty( ProductDeliverySelectorRenderer::class, $name );
		if ( \PHP_VERSION_ID < 80500 ) {
			$property->setAccessible( true );
		}

		return $property->getValue( $renderer );
	}
}
