<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Embeds;

use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedBlocks;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedContext;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use CetechDeliveryEngine\Tests\Support\Embeds\EmbedTestKit;
use PHPUnit\Framework\TestCase;

/**
 * DE-EMBED-001 blocks: dynamic, server-rendered, nestable in Group / Columns / Row, shipped under
 * assets/ (the release package copies assets/, not a top-level blocks/ folder), and storing only a
 * product id and a layout hint.
 */
final class DeliveryEmbedBlocksTest extends TestCase {

	private EmbedTestKit $kit;

	protected function setUp(): void {
		$this->kit = new EmbedTestKit();
		if ( ! defined( 'CETECH_DE_PATH' ) ) {
			define( 'CETECH_DE_PATH', dirname( __DIR__, 3 ) . DIRECTORY_SEPARATOR );
		}
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', CETECH_DE_PATH );
		}
	}

	protected function tearDown(): void {
		EmbedTestKit::tear_down();
	}

	public function test_block_json_is_valid_for_every_block(): void {
		foreach ( EmbedNames::blocks() as $name => $component ) {
			$dir  = self::blocks_dir() . '/' . EmbedNames::block_folder( $name );
			$json = json_decode( (string) file_get_contents( $dir . '/block.json' ), true, 512, JSON_THROW_ON_ERROR );

			self::assertSame( $name, $json['name'], $name );
			self::assertSame( 3, $json['apiVersion'], $name );
			self::assertSame( 'cetech-woocommerce-delivery-engine', $json['textdomain'], $name );
			self::assertSame( 'file:./render.php', $json['render'], $name );
			self::assertFileExists( $dir . '/render.php' );
			self::assertSame( EmbedNames::EDITOR_SCRIPT_HANDLE, $json['editorScript'], $name );
			self::assertFalse( $json['supports']['html'], $name );
			self::assertArrayNotHasKey( 'parent', $json, $name . ' nests anywhere (Group, Columns, Row)' );
			self::assertArrayNotHasKey( 'ancestor', $json, $name );
			self::assertArrayNotHasKey( 'save', $json, $name );
			self::assertSame( [ 'default', 'compact' ], $json['attributes']['layout']['enum'], $name );
			self::assertSame( EmbedNames::LAYOUTS, $json['attributes']['layout']['enum'], $name );
			self::assertSame( 'default', $json['attributes']['layout']['default'], $name );
			if ( EmbedNames::COMPONENT_DESTINATION !== $component ) {
				self::assertSame( [ 'type' => 'integer', 'default' => 0 ], $json['attributes']['productId'], $name );
				self::assertSame( [ 'postId', 'postType' ], $json['usesContext'], $name );
			}
			self::assertSame( [], array_diff( array_keys( $json['attributes'] ), [ 'productId', 'layout' ] ), $name . ' stores no price, date or option' );
		}
	}

	public function test_blocks_live_under_assets_so_the_release_package_ships_them(): void {
		self::assertSame( 'assets/blocks', EmbedNames::BLOCKS_RELATIVE_DIR );
		self::assertDirectoryDoesNotExist( dirname( __DIR__, 3 ) . '/blocks' );
		self::assertFileExists( dirname( __DIR__, 3 ) . '/assets/embeds/delivery-embeds-editor.js' );
		$editor = (string) file_get_contents( dirname( __DIR__, 3 ) . '/assets/embeds/delivery-embeds-editor.js' );
		self::assertStringContainsString( 'wp.serverSideRender', $editor );
		self::assertStringContainsString( 'wp.element.createElement', $editor );
		self::assertStringNotContainsString( 'import ', $editor, 'no build step' );
		self::assertStringNotContainsString( 'require(', $editor );
	}

	public function test_registration_waits_for_init_and_registers_each_folder(): void {
		$blocks = new DeliveryEmbedBlocks( $this->kit->service(), self::blocks_dir() );
		$blocks->register();

		self::assertSame( [], $GLOBALS['cetech_de_test_block_types'] );
		self::assertCount( 1, $GLOBALS['cetech_de_test_actions']['init'] );
		$GLOBALS['cetech_de_test_actions']['init'][0]['callback']();

		self::assertSame(
			[ self::blocks_dir() . '/delivery-selector', self::blocks_dir() . '/delivery-info', self::blocks_dir() . '/shopping-destination' ],
			$GLOBALS['cetech_de_test_block_types']
		);
	}

	public function test_render_callback_output_and_the_switch(): void {
		$this->kit->on_product_page();
		$blocks = new DeliveryEmbedBlocks( $this->kit->service(), self::blocks_dir() );
		$blocks->activate();

		self::assertSame( '', DeliveryEmbedBlocks::render( 'delivery-info', [], [], 'class="wp-block-cetech-de-delivery-info"' ), 'switch off' );

		$this->kit->embeds_on();
		$html = DeliveryEmbedBlocks::render( 'delivery-info', [ 'productId' => 101, 'layout' => 'compact' ], [], 'class="wp-block-cetech-de-delivery-info"' );
		self::assertStringStartsWith( '<div class="wp-block-cetech-de-delivery-info"><div class="cetech-de-embed cetech-de-embed--delivery-info cetech-de-embed--layout-compact"', $html );
		self::assertStringEndsWith( '</div>', $html );
		self::assertSame( '', DeliveryEmbedBlocks::render( 'not-a-block', [] ) );
		self::assertSame( '', DeliveryEmbedBlocks::render( 'delivery-info', [ 'productId' => -4 ] ), 'invalid product' );
	}

	public function test_block_context_supplies_the_product_in_a_query_loop(): void {
		$this->kit->embeds_on();
		$context = DeliveryEmbedContext::from_block( [], [ 'postId' => 101, 'postType' => 'product' ] );
		self::assertSame( 101, $context->context_product_id );
		self::assertSame( 0, DeliveryEmbedContext::from_block( [], [ 'postId' => 5, 'postType' => 'page' ] )->context_product_id );

		$blocks = new DeliveryEmbedBlocks( $this->kit->service(), self::blocks_dir() );
		$html   = $blocks->render_block_markup( 'delivery-info', [], [ 'postId' => 101, 'postType' => 'product' ] );
		self::assertStringContainsString( 'data-product-id="101"', $html );
	}

	public function test_render_php_files_delegate_to_the_component_service(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		( new DeliveryEmbedBlocks( $this->kit->service(), self::blocks_dir() ) )->activate();

		$selector    = self::include_render( 'delivery-selector', [ 'productId' => 0 ] );
		$info        = self::include_render( 'delivery-info', [ 'productId' => 101 ] );
		$destination = self::include_render( 'shopping-destination', [ 'layout' => 'compact' ] );

		self::assertStringContainsString( 'data-cetech-de-embed="delivery_selector"', $selector );
		self::assertStringContainsString( 'data-cetech-de-form-bridge="101"', $selector );
		self::assertStringContainsString( 'data-cetech-de-embed="delivery_info"', $info );
		self::assertStringContainsString( 'data-cetech-de-embed="shopping_destination"', $destination );
		self::assertStringStartsWith( '<div>', $destination, 'no wrapper attributes outside a block render' );
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	private static function include_render( string $folder, array $attributes ): string {
		$block = (object) [ 'context' => [] ];
		ob_start();
		( static function ( string $file, array $attributes, object $block ): void {
			include $file;
		} )( self::blocks_dir() . '/' . $folder . '/render.php', $attributes, $block );

		return (string) ob_get_clean();
	}

	private static function blocks_dir(): string {
		return dirname( __DIR__, 3 ) . '/' . EmbedNames::BLOCKS_RELATIVE_DIR;
	}
}
