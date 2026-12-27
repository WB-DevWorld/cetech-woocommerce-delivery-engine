<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\DeliveryStatus;

use CetechDeliveryEngine\Application\Webhooks\WebhookResponse;
use CetechDeliveryEngine\Application\Webhooks\WebhookTransport;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppConsent;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppMessages;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppSender;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppSettings;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

final class WhatsAppMessagesTest extends DeliveryStatusTestCase {

	/** @var list<array{0: string, 1: array<string, string>, 2: array<string, mixed>}> */
	private array $sent = [];

	private ?int $answer = 200;

	public function test_both_switches_ship_off(): void {
		$defaults = ( new FeatureFlags() )->defaults();
		self::assertFalse( $defaults['enable_whatsapp_updates'] );
		self::assertFalse( $defaults['enable_delivery_status_page'] );
	}

	public function test_a_customer_who_agreed_gets_one_message(): void {
		$order    = $this->order( 41 );
		$shipment = $this->shipment( $order, ShipmentStatus::Dispatched );
		$sender   = $this->sender( $this->whatsapp() );
		WhatsAppConsent::record( $order, true );

		$sender->send( $shipment->id, 'dispatched' );

		self::assertCount( 1, $this->sent );
		[ $url, $headers, $body ] = $this->sent[0];
		self::assertStringEndsWith( '/123456789012/messages', $url );
		self::assertSame( 'Bearer test-access-key-0123456789', $headers['authorization'] );
		self::assertSame( '+233244123456', $body['to'] );
		self::assertSame( 'cetech_delivery_dispatched', $body['template']['name'] );
		self::assertSame( [ '41', $this->links->url_for( $order ) ], array_column( $body['template']['components'][0]['parameters'], 'text' ) );
		self::assertStringNotContainsString( 'Ama', (string) json_encode( $body ) );
		self::assertCount( 1, $order->notes );
	}

	public function test_no_message_says_that_a_rider_comes_when_the_parcel_goes_to_a_station(): void {
		$order    = $this->order( 41 );
		$shipment = $this->shipment( $order, ShipmentStatus::OutForDelivery, option: 31 );
		$sender   = $this->sender( $this->whatsapp() );
		WhatsAppConsent::record( $order, true );

		update_option( StationDeliveryOptions::OPTION, [ 31 ] );
		$sender->send( $shipment->id, 'out_for_delivery' );
		self::assertSame( [], $this->sent );

		update_option( StationDeliveryOptions::OPTION, [] );
		$sender->send( $shipment->id, 'out_for_delivery' );
		self::assertCount( 1, $this->sent );
	}

	/** @dataProvider reasons_not_to_send */
	public function test_nothing_is_sent( callable $change ): void {
		$order    = $this->order( 41 );
		$shipment = $this->shipment( $order, ShipmentStatus::Dispatched );
		$settings = $this->whatsapp();
		WhatsAppConsent::record( $order, true );
		$status = $change( $order, $this->flags, $settings ) ?? 'dispatched';

		$this->sender( $settings )->send( $shipment->id, $status );

		self::assertSame( [], $this->sent );
		self::assertSame( [], $order->notes );
	}

	public static function reasons_not_to_send(): array {
		return [
			'never asked'            => [ static function ( \WC_Order $order ): void { $order->delete_meta_data( WhatsAppConsent::META_KEY ); } ],
			'stopped'                => [ static function ( \WC_Order $order ): void { WhatsAppConsent::record( $order, false ); } ],
			'switch off'             => [ static function ( \WC_Order $order, FeatureFlags $flags ): void { $flags->set( WhatsAppSettings::FLAG, false ); } ],
			'page off, cannot stop'  => [ static function ( \WC_Order $order, FeatureFlags $flags ): void { $flags->set( 'enable_delivery_status_page', false ); } ],
			'connection removed'     => [ static function ( \WC_Order $order, FeatureFlags $flags, WhatsAppSettings $settings ): void { $settings->save( '', '', '' ); } ],
			'a copy of the shop'     => [
				static function (): void {
					$stored         = get_option( WhatsAppSettings::OPTION_NAME );
					$stored['site'] = hash( 'sha256', 'https://live.example.test' );
					update_option( WhatsAppSettings::OPTION_NAME, $stored );
				},
			],
			'the status moved on'    => [ static fn (): string => 'out_for_delivery' ],
			'a status without one'   => [ static fn (): string => 'in_transit' ],
			'not a status'           => [ static fn (): string => 'nonsense' ],
		];
	}

	public function test_a_changed_phone_number_needs_a_new_answer(): void {
		$order = $this->order( 41 );
		WhatsAppConsent::record( $order, true );
		$record = $order->get_meta( WhatsAppConsent::META_KEY );

		self::assertStringNotContainsString( '244123456', (string) json_encode( $record ) );
		self::assertTrue( WhatsAppConsent::given( $this->order( 41, [ 'billing_phone' => '+233 244 123 456', 'meta' => [ WhatsAppConsent::META_KEY => $record ] ] ) ) );
		self::assertFalse( WhatsAppConsent::given( $this->order( 41, [ 'billing_phone' => '0244123457', 'meta' => [ WhatsAppConsent::META_KEY => $record ] ] ) ) );
	}

	/** @dataProvider phones */
	public function test_phone_numbers_get_their_country_code( string $phone, string $country, string $expected ): void {
		self::assertSame( $expected, WhatsAppConsent::phone( $this->order( 41, [ 'billing_phone' => $phone, 'billing_country' => $country ] ) ) );
	}

	public static function phones(): array {
		return [
			[ '024 412 3456', 'GH', '+233244123456' ],
			[ '244123456', 'GH', '+233244123456' ],
			[ '233244123456', 'GH', '+233244123456' ],
			[ '00233244123456', 'GB', '+233244123456' ],
			[ '+44 7700 900123', 'GH', '+447700900123' ],
			[ '07700 900123', 'GB', '+447700900123' ],
			[ '0244123456', '', '' ],
			[ '12345', 'GH', '' ],
			[ '', 'GH', '' ],
		];
	}

	public function test_an_unclear_answer_is_noted_and_not_repeated(): void {
		$order    = $this->order( 41 );
		$shipment = $this->shipment( $order, ShipmentStatus::Dispatched );
		$sender   = $this->sender( $this->whatsapp() );
		WhatsAppConsent::record( $order, true );

		foreach ( [ null, 400 ] as $answer ) {
			$this->answer = $answer;
			$sender->send( $shipment->id, 'dispatched' );
		}

		self::assertCount( 2, $this->sent );
		self::assertStringContainsString( 'no answer', $order->notes[0] );
		self::assertStringContainsString( '400', $order->notes[1] );
	}

	public function test_the_access_key_is_stored_encrypted_and_bad_values_change_nothing(): void {
		$settings = $this->whatsapp();
		$stored   = get_option( WhatsAppSettings::OPTION_NAME );
		self::assertStringNotContainsString( 'test-access-key', (string) json_encode( $stored ) );

		foreach ( [ [ 'abc', 'test-access-key-0123456789', 'en' ], [ '123456789012', 'short', 'en' ], [ '123456789012', '', 'English' ], [ '999999999999', '', 'en' ] ] as [ $id, $key, $language ] ) {
			self::assertFalse( $settings->save( $id, $key, $language ) );
			self::assertSame( $stored, get_option( WhatsAppSettings::OPTION_NAME ) );
		}

		self::assertTrue( $settings->save( '123456789012', '', 'en_GB' ), 'An empty key keeps the saved one.' );
		self::assertSame( 'test-access-key-0123456789', $settings->access_key() );
		self::assertSame( 'en_GB', $settings->language() );
	}

	public function test_every_text_follows_whatsapps_rules_and_says_how_to_stop(): void {
		foreach ( WhatsAppMessages::TEXTS as $status => $text ) {
			$case = ShipmentStatus::from( $status );
			self::assertMatchesRegularExpression( '/\A[a-z0-9_]+\z/', (string) WhatsAppMessages::template( $case ) );
			self::assertDoesNotMatchRegularExpression( '/\A\{\{|\}\}\z/', $text, 'WhatsApp refuses a text that starts or ends with a variable.' );
			self::assertSame( 1, substr_count( $text, '{{order_number}}' ) );
			self::assertSame( 1, substr_count( $text, '{{status_link}}' ) );
			self::assertStringEndsWith( 'You can stop these messages on that page.', $text );
			self::assertStringContainsString( $text, (string) file_get_contents( dirname( __DIR__, 3 ) . '/docs/operations/WHATSAPP_MESSAGES.md' ), 'The guide holds the texts to submit.' );
		}
	}

	private function sender( WhatsAppSettings $settings ): WhatsAppSender {
		$record = function ( string $url, array $headers, string $body ): ?int {
			$this->sent[] = [ $url, $headers, json_decode( $body, true ) ];

			return $this->answer;
		};

		return new WhatsAppSender(
			$settings,
			$this->links,
			$this->shipments,
			new class( $record ) implements WebhookTransport {
				public function __construct( private \Closure $record ) {
				}

				public function post( string $url, array $headers, string $body ): WebhookResponse {
					return new WebhookResponse( ( $this->record )( $url, $headers, $body ) );
				}
			}
		);
	}
}
