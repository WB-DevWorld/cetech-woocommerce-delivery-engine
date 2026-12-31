<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\ProductMessage;

use CetechDeliveryEngine\Application\ProductMessage\OrderProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageFactsReader;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\ProductMessagesModule;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageKind;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageWait;
use CetechDeliveryEngine\Presentation\Admin\ProductMessages\ProductMessagesPage;
use CetechDeliveryEngine\Presentation\Frontend\OutsideProductPage;
use CetechDeliveryEngine\Presentation\Frontend\ProductMessages\ProductMessageHooks;
use CetechDeliveryEngine\Presentation\Frontend\ProductMessages\ProductMessageView;
use CetechDeliveryEngine\Support\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class ProductMessagePlacesTest extends ProductMessageTestCase {

	private const UNSAFE = 'Big & <b>heavy</b> "x"';

	public function test_an_order_keeps_what_its_customer_was_told(): void {
		$product = self::product( 1 );
		$item    = new \WC_Order_Item_Product( [ 'product' => $product ] );
		$store   = self::save( self::pre_order(), self::message( 'a', [ 'places' => [ ProductMessage::ON_PRODUCT ] ] ) );
		( new OrderProductMessages( new ProductMessages( $store, $this->reader(), fn (): int => $this->now ) ) )->keep_on_line( $item );

		$kept = json_decode( (string) $item->get_meta( OrderProductMessages::META ), true );
		self::assertSame( [ 'id' => 'pppppppp', 'version' => 1, 'kind' => 'pre_order', 'text' => 'Pre-order', 'wait' => [ 'min' => 2, 'max' => 3, 'unit' => 'weeks' ], 'wait_text' => 'Ready in 2 to 3 weeks', 'on_order' => true ], $kept['messages'][0] );

		$store->delete( 'pppppppp' );
		self::assertSame( [ 'Pre-order – Ready in 2 to 3 weeks' ], OrderProductMessages::lines( $item, true ) );
		self::assertSame( [ 'Pre-order – Ready in 2 to 3 weeks', 'Message a' ], OrderProductMessages::lines( $item, false ), 'Staff see all of them.' );
	}

	public function test_the_checkout_block_brings_an_open_order_up_to_date_when_it_is_placed(): void {
		$item = new \WC_Order_Item_Product( [ 'product' => self::product( 1 ) ] );
		( new OrderProductMessages( $this->messages( self::message( 'a' ) ) ) )->keep_on_line( $item );
		self::assertNotSame( '', $item->get_meta( OrderProductMessages::META ) );

		$order = new \WC_Order( [ 'items' => [ $item ] ] );
		$store = new ProductMessageStore();
		$store->delete( 'aaaaaaaa' );
		( new OrderProductMessages( new ProductMessages( $store, $this->reader() ) ) )->keep_on_order( $order );
		self::assertSame( '', $item->get_meta( OrderProductMessages::META ) );
	}

	#[RunInSeparateProcess]
	public function test_a_fault_never_stops_an_order_and_is_logged_once(): void {
		$GLOBALS['cetech_de_log'] = [];
		eval( 'function wc_get_logger(): object { return new class() { public function log( string $level, string $message, array $context ): void { $GLOBALS["cetech_de_log"][] = $level . " " . $context["error"]; throw new \RuntimeException( "disk full" ); } }; }' ); // phpcs:ignore Squiz.PHP.Eval -- this test's own process only.
		$broken   = static fn (): never => throw new \RuntimeException( 'database gone' );
		$store    = self::save( self::message( 'a', [ 'types' => [ 'in_store' ] ] ) );
		$messages = new ProductMessages( $store, new ProductMessageFactsReader( $broken, $broken, new FeatureFlags() ), null, new Logger() );
		$orders   = new OrderProductMessages( $messages );
		$item     = new \WC_Order_Item_Product( [ 'product' => self::product( 1 ) ] );
		$orders->keep_on_line( $item );
		$orders->keep_on_order( new \WC_Order( [ 'items' => [ $item ] ] ) );

		self::assertSame( '', $item->get_meta( OrderProductMessages::META ) );
		self::assertSame( [], ( new ProductMessageHooks( $messages ) )->in_cart( [], [ 'data' => self::product( 1 ) ] ) );
		self::assertSame( [ 'warning RuntimeException: database gone' ], $GLOBALS['cetech_de_log'] );
	}

	public function test_messages_that_cannot_be_read_are_left_out(): void {
		$messages = new ProductMessages( self::save( self::message( 'a' ) ), $this->reader(), static fn (): never => throw new \RuntimeException( 'fault' ) );

		self::assertFalse( $messages->anything_to_show() );
		self::assertSame( [], $messages->for_product( self::product( 1 ) ) );
	}

	public function test_a_line_that_cannot_be_read_or_saved_never_stops_an_order(): void {
		$unreadable = new class() extends \WC_Order_Item_Product {
			public function get_product(): mixed {
				throw new \RuntimeException( 'no product' );
			}
		};
		$unsavable = new class( [ 'product' => self::product( 1 ) ] ) extends \WC_Order_Item_Product {
			public function save(): void {
				throw new \RuntimeException( 'not saved' );
			}
		};
		$good   = new \WC_Order_Item_Product( [ 'product' => self::product( 1 ) ] );
		$orders = new OrderProductMessages( $this->messages( self::message( 'a' ) ) );
		$orders->keep_on_line( $unreadable );
		$orders->keep_on_order( new \WC_Order( [ 'items' => [ $unreadable, $unsavable, $good ] ] ) );

		self::assertSame( [ 'Message a' ], OrderProductMessages::lines( $good, true ) );
	}

	public function test_broken_order_data_prints_nothing(): void {
		foreach ( [ 'broken', '{"format":2,"messages":[{"text":"x","on_order":true}]}', '{"format":1,"messages":["x",{"text":[]}]}' ] as $saved ) {
			self::assertSame( [], OrderProductMessages::lines( new \WC_Order_Item_Product( [ 'meta' => [ OrderProductMessages::META => $saved ] ] ), false ) );
		}
	}

	public function test_what_staff_typed_is_escaped_everywhere(): void {
		$messages = $this->messages( self::message( 'a', [ 'text' => self::UNSAFE ] ) );
		$product  = self::product( 1 );
		$item     = new \WC_Order_Item_Product( [ 'product' => $product ] );
		( new OrderProductMessages( $messages ) )->keep_on_line( $item );
		$shown = $messages->for_product( $product );
		ob_start();
		ProductMessageView::print_order_lines( $item, true );
		$pages = [ ProductMessageView::render( $shown, [ 7 => $shown ], 1 ), (string) ob_get_clean(), ( new ProductMessageHooks( $messages ) )->in_cart( [], [ 'data' => $product ] )[0]['value'] ];

		foreach ( $pages as $html ) {
			self::assertStringContainsString( esc_html( self::UNSAFE ), $html );
			self::assertStringNotContainsString( '<b>', $html );
		}
	}

	public function test_the_cart_gets_one_row_and_other_rows_stay(): void {
		$hooks = new ProductMessageHooks( $this->messages( self::pre_order(), self::message( 'a' ), self::message( 'b', [ 'places' => [ ProductMessage::ON_LISTS ] ] ) ) );

		self::assertSame( [ [ 'key' => 'Size', 'value' => 'Large' ], [ 'key' => 'Please note', 'value' => 'Pre-order – Ready in 2 to 3 weeks; Message a' ] ], $hooks->in_cart( [ [ 'key' => 'Size', 'value' => 'Large' ] ], [ 'data' => self::product( 1 ) ] ) );
		self::assertSame( [], $hooks->in_cart( [], [ 'data' => self::product( 2, self::chosen( 'none' ) ) ] ) );
	}

	public function test_a_page_gets_the_end_of_a_message_but_never_a_message_that_has_not_started(): void {
		$messages = $this->messages( self::message( 'a', [ 'ends_at' => self::NOW + 60 ] ), self::message( 'b', [ 'text' => 'Secret', 'starts_at' => self::NOW + 1 ] ) );
		$html     = ProductMessageView::render( $messages->for_product( self::product( 1 ) ) );

		self::assertStringContainsString( 'data-cetech-de-ends="' . ( self::NOW + 60 ) . '"', $html );
		self::assertStringNotContainsString( 'Secret', $html );
		self::assertSame( '', ProductMessageView::render( [] ) );
	}

	/** @param array<string, mixed> $change */
	#[DataProvider( 'typed' )]
	public function test_the_form_says_what_is_wrong( array $change, string $answer ): void {
		$read = ProductMessagesPage::read( $change + self::form(), null );
		self::assertIsString( $read );
		self::assertStringContainsString( $answer, $read );
	}

	/** @return iterable<string, array{array<string, mixed>, string}> */
	public static function typed(): iterable {
		yield 'no kind' => [ [ 'kind' => 'x' ], 'Choose what' ];
		yield 'no text' => [ [ 'kind' => 'notice', 'wait' => 'none' ], 'Type the message' ];
		yield 'no waiting time' => [ [ 'wait' => 'none' ], 'how long' ];
		yield 'empty waiting time' => [ [ 'wait_min' => '' ], 'Fill in the waiting time' ];
		yield 'impossible day' => [ [ 'wait' => 'from', 'wait_from' => '2027-02-31' ], 'Fill in the waiting time' ];
		yield 'unreadable start' => [ [ 'starts_at' => 'soon' ], 'Check the start' ];
		yield 'end before start' => [ [ 'starts_at' => '2027-01-02T10:00', 'ends_at' => '2027-01-01T10:00' ], 'after the start' ];
		yield 'no place' => [ [ 'places' => [] ], 'at least one place' ];
	}

	public function test_the_form_saves_in_the_shops_time_zone_and_drops_conditions_that_do_not_apply(): void {
		$GLOBALS['cetech_de_test_options']['timezone_string'] = 'Asia/Tokyo';
		$old  = self::pre_order();
		$read = ProductMessagesPage::read( [ 'version' => '1', 'wait_min' => '3', 'wait_max' => '', 'starts_at' => '2027-01-10T21:00', 'types' => [ 'in_store', 'made_up' ], 'stock' => [ 'in_stock' ], 'categories' => [ '5', 'x' ] ] + self::form(), $old );

		self::assertInstanceOf( ProductMessage::class, $read );
		self::assertSame( [ $old->id, 2, ProductMessageKind::PreOrder, self::NOW ], [ $read->id, $read->version, $read->kind, $read->starts_at ] );
		self::assertEquals( ProductMessageWait::between( 3, 3, 'weeks' ), $read->wait );
		self::assertSame( [ [], [], [] ], [ $read->types, $read->categories, $read->stock ] );

		$automatic = ProductMessagesPage::read( [ 'products' => 'automatic', 'types' => [ 'in_store', 'made_up' ], 'categories' => [ '5', 'x' ] ] + self::form(), null );
		self::assertInstanceOf( ProductMessage::class, $automatic );
		self::assertSame( [ [ 'in_store' ], [ 5 ], 1 ], [ $automatic->types, $automatic->categories, $automatic->version ] );
	}

	/** @return array<string, mixed> */
	private static function form(): array {
		return [ 'kind' => 'pre_order', 'text' => '', 'wait' => 'between', 'wait_min' => '2', 'wait_max' => '3', 'wait_unit' => 'weeks', 'active' => '1', 'places' => [ 'product' ], 'products' => 'chosen' ];
	}

	public function test_switched_off_only_old_orders_show_their_messages(): void {
		$container = new ServiceContainer();
		$container->singleton( FeatureFlags::class, static fn (): FeatureFlags => new FeatureFlags() );
		$module = new ProductMessagesModule();
		$module->register( $container );
		$module->boot( $container );
		$switch = 'cetech_de_' . ProductMessagesModule::SWITCH;
		$pages  = 'cetech_de_' . OutsideProductPage::SWITCH;
		self::assertSame( [ 'woocommerce_order_item_meta_end', 'woocommerce_after_order_itemmeta', 'add_option_' . $switch, 'add_option_' . $pages, 'update_option_' . $switch, 'update_option_' . $pages ], array_keys( $GLOBALS['cetech_de_test_actions'] ) );
		self::assertSame( [], $GLOBALS['cetech_de_test_filters'] );
	}
}
