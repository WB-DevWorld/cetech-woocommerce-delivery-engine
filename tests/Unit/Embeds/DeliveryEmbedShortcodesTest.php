<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Embeds;

use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedContext;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedShortcodes;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use CetechDeliveryEngine\Tests\Support\Embeds\EmbedTestKit;
use PHPUnit\Framework\TestCase;

/**
 * DE-EMBED-001 / DE-CTX-007 shortcodes: registered under the existing prefix, empty while the
 * switch is off (no raw `[...]` text), the current product by default, attributes sanitised.
 */
final class DeliveryEmbedShortcodesTest extends TestCase {

	private EmbedTestKit $kit;

	protected function setUp(): void {
		$this->kit = new EmbedTestKit();
	}

	protected function tearDown(): void {
		EmbedTestKit::tear_down();
	}

	public function test_three_tags_are_registered_from_one_names_class(): void {
		( new DeliveryEmbedShortcodes( $this->kit->service() ) )->register();

		self::assertSame(
			[ 'cetech_de_delivery_selector', 'cetech_de_delivery_info', 'cetech_de_shopping_destination' ],
			array_keys( $GLOBALS['cetech_de_test_shortcodes'] )
		);
		self::assertSame( array_keys( EmbedNames::shortcodes() ), array_keys( $GLOBALS['cetech_de_test_shortcodes'] ) );
	}

	public function test_switch_off_every_shortcode_renders_an_empty_string(): void {
		$this->kit->on_product_page();
		$this->kit->remember_accra();
		$shortcodes = new DeliveryEmbedShortcodes( $this->kit->service() );
		$shortcodes->register();

		foreach ( $GLOBALS['cetech_de_test_shortcodes'] as $tag => $callback ) {
			self::assertSame( '', $callback( [ 'product_id' => '101' ], null, $tag ), $tag );
			self::assertSame( '', $callback( '', null, $tag ), $tag . ' without attributes' );
		}
		self::assertSame( [], $GLOBALS['cetech_de_test_enqueued_scripts'], 'no assets while off' );
	}

	public function test_switch_on_renders_each_component_through_the_service(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$shortcodes = new DeliveryEmbedShortcodes( $this->kit->service() );

		$selector    = $shortcodes->render_shortcode( '', null, EmbedNames::SHORTCODE_SELECTOR );
		$info        = $shortcodes->render_shortcode( [ 'product_id' => '101' ], null, EmbedNames::SHORTCODE_INFO );
		$destination = $shortcodes->render_shortcode( [], null, EmbedNames::SHORTCODE_DESTINATION );

		self::assertStringContainsString( 'data-cetech-de-embed="delivery_selector"', $selector );
		self::assertStringContainsString( 'data-cetech-de-embed="delivery_info"', $info );
		self::assertStringContainsString( 'data-cetech-de-embed="shopping_destination"', $destination );
		self::assertSame( '', $shortcodes->render_shortcode( [], null, 'cetech_de_unknown' ) );
	}

	public function test_explicit_product_id_and_upper_case_attribute_names(): void {
		$this->kit->embeds_on();
		$shortcodes = new DeliveryEmbedShortcodes( $this->kit->service() );

		$html = $shortcodes->render_shortcode( [ 'PRODUCT_ID' => ' 101 ', 'Layout' => 'compact' ], null, EmbedNames::SHORTCODE_INFO );

		self::assertStringContainsString( 'data-product-id="101"', $html );
		self::assertStringContainsString( 'data-cetech-de-layout="compact"', $html );
	}

	public function test_no_current_product_renders_nothing(): void {
		$this->kit->embeds_on();
		$shortcodes = new DeliveryEmbedShortcodes( $this->kit->service() );

		self::assertSame( '', $shortcodes->render_shortcode( '', null, EmbedNames::SHORTCODE_SELECTOR ) );
		self::assertSame( '', $shortcodes->render_shortcode( [ 'product_id' => '' ], null, EmbedNames::SHORTCODE_INFO ) );
	}

	public function test_context_parsing_rejects_anything_but_a_positive_integer(): void {
		self::assertSame( 0, DeliveryEmbedContext::from_shortcode( '' )->product_id );
		self::assertFalse( DeliveryEmbedContext::from_shortcode( [ 'product_id' => '0' ] )->product_id_invalid );
		self::assertSame( 42, DeliveryEmbedContext::from_shortcode( [ 'product_id' => '42' ] )->product_id );
		foreach ( [ '-1', '4.2', '42abc', 'abc', '1e3', ' ', '99999999999999999999' ] as $raw ) {
			$context = DeliveryEmbedContext::from_shortcode( [ 'product_id' => $raw ] );
			self::assertTrue( $context->product_id_invalid || 0 === $context->product_id, $raw );
			self::assertSame( 0, $context->product_id, $raw );
		}
		self::assertSame( 'default', DeliveryEmbedContext::from_shortcode( [ 'layout' => 'mobile' ] )->layout );
	}
}
