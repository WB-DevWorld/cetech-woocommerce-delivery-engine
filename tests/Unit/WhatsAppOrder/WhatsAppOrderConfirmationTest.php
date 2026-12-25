<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\WhatsAppOrder;

use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationMessage;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationNote;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationSettings;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Presentation\Admin\OrderConfirmationSettingsRows;
use CetechDeliveryEngine\Presentation\Frontend\WhatsAppOrderConfirmation;
use PHPUnit\Framework\TestCase;

/** The order confirmation that customers send to the shop from their own WhatsApp. */
final class WhatsAppOrderConfirmationTest extends TestCase {

	private const GLOBALS_USED = [ 'cetech_de_test_options', 'cetech_de_test_wc' ];

	/** @var array<string, mixed> */
	private array $saved = [];

	private OrderConfirmationSettings $settings;

	protected function setUp(): void {
		parent::setUp();
		foreach ( self::GLOBALS_USED as $name ) {
			$this->saved[ $name ] = $GLOBALS[ $name ] ?? null;
			$GLOBALS[ $name ]     = [];
		}
		$GLOBALS['cetech_de_test_wc'] = (object) [
			'countries' => new class() {
				public function get_base_country(): string {
					return 'GH';
				}
				public function get_country_calling_code( string $country ): string {
					return 'GH' === $country ? '+233' : '';
				}
			},
		];
		$flags = new FeatureFlags();
		$flags->set( OrderConfirmationSettings::FLAG, true );
		$this->settings = new OrderConfirmationSettings( $flags );
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}
		$_POST = [];
		parent::tearDown();
	}

	/** @param array<string, mixed> $data */
	private function order( array $data = [] ): \WC_Order {
		return new class( $data + [
			'id'                   => 41,
			'order_number'         => 'CB-1042',
			'status'               => 'processing',
			'billing_first_name'   => 'Ama',
			'billing_last_name'    => 'Mensah',
			'billing_phone'        => '020 000 0000',
			'billing_email'        => 'ama@example.test',
			'payment_method'       => 'paystack',
			'payment_method_title' => 'Paystack',
			'date_paid'            => new \DateTimeImmutable(),
			'total'                => '450',
			'currency'             => 'GHS',
		] ) extends \WC_Order {
			public ?string $note = null;
			public function get_customer_note(): string {
				return $this->note ?? parent::get_customer_note();
			}
			public function set_customer_note( string $note ): void {
				$this->note = $note;
			}
			public function get_shipping_method(): string {
				return 'Next day';
			}
			public function get_shipping_city(): string {
				return 'Accra';
			}
			public function get_billing_city(): string {
				return 'Tema';
			}
		};
	}

	private function text( \WC_Order $order ): string {
		return ( new OrderConfirmationMessage() )->text( $order, $this->settings->text( OrderConfirmationSettings::MESSAGE ) );
	}

	public function test_nothing_is_shown_before_a_number_is_saved(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ OrderConfirmationSettings::FLAG ] );
		self::assertFalse( $this->settings->is_ready() );
		self::assertTrue( $this->settings->save( '020 000 0000', true, [] ) );
		self::assertSame( '233200000000', $this->settings->number() );
		self::assertTrue( $this->settings->is_ready() );
	}

	public function test_an_unusable_number_keeps_the_saved_one(): void {
		$this->settings->save( '+44 7700 900123', true, [] );
		self::assertFalse( $this->settings->save( '020 000 0000 / 024 000 0000', false, [ OrderConfirmationSettings::BUTTON => 'Send it' ] ) );
		self::assertSame( '447700900123', $this->settings->number() );
		self::assertSame( 'Send it', $this->settings->text( OrderConfirmationSettings::BUTTON ) );
		self::assertFalse( $this->settings->asks_at_checkout() );
	}

	public function test_only_changed_texts_are_saved(): void {
		$this->settings->save( '', true, [
			OrderConfirmationSettings::HEADING => OrderConfirmationSettings::default_text( OrderConfirmationSettings::HEADING ),
			OrderConfirmationSettings::BUTTON  => '',
			OrderConfirmationSettings::MESSAGE => "Order {order_number}\r\n{items}",
		] );
		self::assertSame( [ 'number' => '', 'checkout' => true, 'message' => "Order {order_number}\n{items}" ], get_option( OrderConfirmationSettings::OPTION ) );
		self::assertSame( 'Send Order Confirmation to Fulfilment via WhatsApp', $this->settings->text( OrderConfirmationSettings::BUTTON ) );
	}

	public function test_the_message_holds_what_the_team_needs_and_no_contact_details(): void {
		$order = $this->order();
		$order->add_product_item( 1, 2, 'Cordless &amp; quiet <b>drill</b>' );
		$text = $this->text( $order );
		self::assertStringContainsString( "order CB-1042.\nName: Ama Mensah\nItems: 2 × Cordless & quiet drill\n", $text );
		self::assertStringContainsString( "Payment: Paystack (paid)\nDelivery: Next day, Accra", $text );
		self::assertStringNotContainsString( '000 0000', $text );
		self::assertStringNotContainsString( 'example.test', $text );
	}

	public function test_paid_is_said_only_when_the_shop_recorded_it(): void {
		self::assertStringContainsString( 'Paystack (payment not confirmed yet)', $this->text( $this->order( [ 'status' => 'on-hold', 'date_paid' => null ] ) ) );
		self::assertStringContainsString( "Payment: Cash on delivery\n", $this->text( $this->order( [ 'payment_method' => 'cod', 'payment_method_title' => 'Cash on delivery' ] ) ) );
	}

	public function test_long_orders_are_cut_and_empty_lines_left_out(): void {
		$order = $this->order( [ 'total' => '0', 'billing_first_name' => '', 'billing_last_name' => '' ] );
		foreach ( range( 1, 13 ) as $id ) {
			$order->add_product_item( $id, 1, 'Tool ' . $id . ' {total}' );
		}
		$text = $this->text( $order );
		self::assertStringContainsString( "Items:\n- 1 × Tool 1 {total}\n", $text );
		self::assertStringContainsString( "\n- 1 × Tool 10 {total}\n- and 3 more products\n", $text );
		self::assertStringNotContainsString( 'Tool 11', $text );
		self::assertStringNotContainsString( 'Name:', $text );
		self::assertStringNotContainsString( 'Payment:', $text );
	}

	public function test_the_link_carries_the_message_whole(): void {
		$url = OrderConfirmationMessage::url( '233200000000', OrderConfirmationMessage::with_note( "Order 1 & 2\nTotal: ₵5", ' Please #call ' ) );
		self::assertSame( 'https://wa.me/233200000000?text=Order%201%20%26%202%0ATotal%3A%20%E2%82%B55%0A%0APlease%20%23call', $url );
	}

	public function test_the_text_from_checkout_joins_the_order_note_once(): void {
		$page  = new WhatsAppOrderConfirmation( $this->settings, static fn (): OrderConfirmationMessage => new OrderConfirmationMessage() );
		$order = $this->order( [ 'customer_note' => 'Blue gate' ] );

		$_POST[ WhatsAppOrderConfirmation::FIELD ] = 'Call <i>first</i>';
		$page->save_classic_note( $order );
		$page->save_classic_note( $order );
		self::assertSame( "Blue gate\n\nCall first", $order->get_customer_note() );

		OrderConfirmationNote::erase( $order );
		self::assertSame( 'Blue gate', $order->get_customer_note() );
		self::assertSame( '', OrderConfirmationNote::read( $order ) );
	}

	public function test_an_empty_or_strange_text_changes_nothing(): void {
		$page  = new WhatsAppOrderConfirmation( $this->settings, static fn (): OrderConfirmationMessage => new OrderConfirmationMessage() );
		$order = $this->order( [ 'customer_note' => 'Blue gate' ] );

		foreach ( [ '   ', [ 'a' ], str_repeat( 'x', 600 ) ] as $value ) {
			$_POST[ WhatsAppOrderConfirmation::FIELD ] = $value;
			$page->save_classic_note( $order );
		}
		self::assertSame( "Blue gate\n\n" . str_repeat( 'x', WhatsAppOrderConfirmation::NOTE_LENGTH ), $order->get_customer_note() );
	}

	public function test_the_settings_form_saves_its_own_fields_only_when_they_were_sent(): void {
		$rows = new OrderConfirmationSettingsRows( $this->settings );
		self::assertSame( '', $rows->save( [ 'whatsapp_order_number' => '+233 20 000 0000', 'whatsapp_order_heading' => 'Tell us' ] ) );
		self::assertFalse( $this->settings->asks_at_checkout() );
		self::assertSame( '', $rows->save( [ 'something_else' => '1' ] ) );
		self::assertSame( 'Tell us', $this->settings->text( OrderConfirmationSettings::HEADING ) );
		self::assertStringContainsString( 'was not saved', $rows->save( [ 'whatsapp_order_number' => 'call us' ] ) );
	}
}
