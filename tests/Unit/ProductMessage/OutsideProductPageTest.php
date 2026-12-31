<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\ProductMessage;

use CetechDeliveryEngine\Application\ProductMessage\ProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Presentation\Admin\ProductMessages\ProductMessagesPage;
use CetechDeliveryEngine\Presentation\Frontend\OutsideProductPage;
use CetechDeliveryEngine\Presentation\Frontend\ProductMessages\ProductMessageHooks;

/** The switch for what the plugin shows away from a product's own page. */
final class OutsideProductPageTest extends ProductMessageTestCase {

	private const LIST_PLACES = [ 'woocommerce_before_shop_loop_item', 'woocommerce_after_shop_loop_item_title', 'woocommerce_after_shop_loop_item', 'render_block_woocommerce/product-price', 'render_block_woocommerce/product-template', 'woocommerce_blocks_product_grid_item_html' ];

	private ProductMessages $shown;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/stubs/wordpress-frontend-stubs.php';
		$this->page_of( 0 );
		$this->shown = $this->messages( self::message( 'a' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_is_product'], $GLOBALS['cetech_de_test_queried_id'], $GLOBALS['cetech_de_test_the_id'], $GLOBALS['wp_current_filter'], $GLOBALS['product'] );
		parent::tearDown();
	}

	public function test_lists_are_left_alone_until_the_switch_is_on(): void {
		$this->hooks()->register();
		self::assertSame( [], array_intersect( self::LIST_PLACES, $this->places() ) );
		self::assertContains( 'woocommerce_single_product_summary', $this->places() );
		self::assertContains( 'woocommerce_get_item_data', $this->places(), 'The cart is not a list.' );

		$this->switch_on();
		$this->hooks()->register();
		self::assertSame( self::LIST_PLACES, array_values( array_intersect( self::LIST_PLACES, $this->places() ) ) );
	}

	public function test_a_quick_view_or_another_products_page_shows_nothing_until_the_switch_is_on(): void {
		foreach ( [ 0, 2 ] as $page ) {
			$this->page_of( $page );
			self::assertSame( '', $this->printed_for( 1 ), "page {$page}" );
		}
		$this->page_of( 1 );
		self::assertStringContainsString( 'Message a', $this->printed_for( 1 ) );

		$this->page_of( 0 );
		$this->switch_on();
		self::assertStringContainsString( 'Message a', $this->printed_for( 1 ) );
	}

	public function test_a_shortcode_stays_where_an_editor_put_it_but_not_in_a_listed_short_description(): void {
		self::product( 1 );
		$short = static function ( ProductMessageHooks $hooks ): string {
			$GLOBALS['wp_current_filter'] = [ 'woocommerce_short_description' ];
			$GLOBALS['cetech_de_test_the_id'] = 1;

			return $hooks->shortcode( [ 'product_id' => '1' ] );
		};
		self::assertStringContainsString( 'Message a', $this->hooks()->shortcode( [ 'product_id' => '1' ] ) );
		self::assertSame( '', $short( $this->hooks() ) );

		$this->page_of( 1 );
		self::assertStringContainsString( 'Message a', $short( $this->hooks() ) );

		$this->page_of( 0 );
		$this->switch_on();
		self::assertStringContainsString( 'Message a', $short( $this->hooks() ) );
	}

	public function test_staff_read_on_the_messages_page_that_lists_are_off(): void {
		foreach ( [ 'off' => false, 'on' => true ] as $state => $lists_are_on ) {
			$page = ( new \ReflectionClass( ProductMessagesPage::class ) )->newInstanceWithoutConstructor();
			foreach ( [ 'store' => new ProductMessageStore(), 'messages' => $this->shown, 'lists_are_on' => $lists_are_on ] as $name => $value ) {
				( new \ReflectionProperty( $page, $name ) )->setValue( $page, $value );
			}
			ob_start();
			( new \ReflectionMethod( $page, 'render_list' ) )->invoke( $page );
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'Message a', $html );
			self::assertSame( ! $lists_are_on, str_contains( $html, 'show no messages now' ), $state );
		}
	}

	private function hooks(): ProductMessageHooks {
		return new ProductMessageHooks( $this->shown );
	}

	private function printed_for( int $id ): string {
		$GLOBALS['product'] = self::product( $id );
		ob_start();
		$this->hooks()->print_on_product();

		return (string) ob_get_clean();
	}

	private function page_of( int $product_id ): void {
		$GLOBALS['cetech_de_test_is_product'] = $product_id > 0;
		$GLOBALS['cetech_de_test_queried_id'] = $product_id;
		unset( $GLOBALS['wp_current_filter'] );
	}

	private function switch_on(): void {
		( new FeatureFlags() )->set( OutsideProductPage::SWITCH, true );
	}

	/** @return list<string> */
	private function places(): array {
		return array_keys( $GLOBALS['cetech_de_test_actions'] + $GLOBALS['cetech_de_test_filters'] );
	}
}
