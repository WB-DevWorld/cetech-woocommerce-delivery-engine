<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\DeliveryStatus;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLookup;
use CetechDeliveryEngine\Application\Shipment\CustomerShipmentQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusChangeRequest;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppConsent;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppSettings;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Presentation\Frontend\CustomerShipmentRenderer;
use CetechDeliveryEngine\Presentation\Frontend\DeliveryStatusPage;

final class DeliveryStatusPageTest extends DeliveryStatusTestCase {

	public function test_it_shows_each_recorded_step_and_nothing_private(): void {
		$order    = $this->order( 41 );
		$shipment = $this->shipment( $order );
		$status   = new ShipmentStatusService( $this->shipments, new ShipmentOperationsIssueStore() );

		foreach ( [
			[ ShipmentStatus::Processing, false ],
			[ ShipmentStatus::Dispatched, false ],
			[ ShipmentStatus::Processing, true ],
			[ ShipmentStatus::Dispatched, false ],
			[ ShipmentStatus::OutForDelivery, false ],
			[ ShipmentStatus::FailedAttempt, false ],
		] as [ $to, $correction ] ) {
			$request = $correction ? ShipmentStatusChangeRequest::staff_correction( 'Private reason', 9 ) : ShipmentStatusChangeRequest::staff_normal( 'Private reason', 9 );
			self::assertTrue( $status->change( $shipment->id, $to, $request )->ok, $to->value );
		}

		$html = $this->show( $order );
		preg_match_all( '~shipment__step">([^<]+)<~', $html, $steps );

		// The corrected "Dispatched" did not happen, so it shows once.
		self::assertSame( [ 'Delivery attempt failed', 'Out for delivery', 'Dispatched', 'Being prepared', 'Order received' ], $steps[1] );
		self::assertStringContainsString( 'Drill × 2', $html );
		foreach ( [ 'Private reason', 'correction', 'Secretname', 'Example.test', '412 3456', 'wc_order_41' ] as $private ) {
			self::assertStringNotContainsString( $private, $html );
		}
	}

	public function test_the_block_ships_with_the_release_and_saves_nothing_about_an_order(): void {
		$dir  = dirname( __DIR__, 3 ) . '/assets/blocks/delivery-status';
		$json = json_decode( (string) file_get_contents( $dir . '/block.json' ), true, 16, JSON_THROW_ON_ERROR );

		self::assertSame( \CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks::BLOCK, $json['name'] );
		self::assertArrayNotHasKey( 'attributes', $json );
		self::assertSame( 'file:./editor.js', $json['editorScript'] );
		self::assertStringContainsString( "'" . $json['name'] . "'", (string) file_get_contents( $dir . '/editor.js' ) );
		self::assertContains( 'wp-block-editor', ( require $dir . '/editor.asset.php' )['dependencies'] );
	}

	public function test_a_pickup_shows_how_long_it_is_kept(): void {
		$order    = $this->order( 41 );
		$shipment = $this->shipment( $order, ShipmentStatus::Processing, 'store_pickup' );
		( new ShipmentStatusService( $this->shipments, new ShipmentOperationsIssueStore() ) )->change( $shipment->id, ShipmentStatus::ReadyForCollection, ShipmentStatusChangeRequest::staff_normal( '', 9 ) );

		self::assertStringContainsString( 'We’ll keep your items until', $this->show( $order ) );
	}

	/** @dataProvider messages */
	public function test_an_order_without_shipments_says_where_it_stands( string $status, string $text ): void {
		self::assertStringContainsString( $text, $this->show( $this->order( 41, [ 'status' => $status ] ) ) );
	}

	public static function messages(): array {
		return [
			[ 'processing', 'We have your order.' ],
			[ 'pending', 'isn’t paid yet' ],
			[ 'on-hold', 'waiting for your payment' ],
			[ 'cancelled', 'was cancelled' ],
			[ 'refunded', 'was refunded' ],
		];
	}

	public function test_an_unknown_order_and_a_wrong_contact_get_the_same_answer(): void {
		$this->order( 41 );
		$answers = [];
		foreach ( [ [ '41', 'other@example.test' ], [ '4100', 'ama@example.test' ] ] as [ $number, $contact ] ) {
			$page = $this->page();
			self::assertSame( '', $page->find( $number, $contact, '10.0.0.1' ) );
			$answers[] = $page->render();
		}

		self::assertStringContainsString( 'We couldn’t find', $answers[0] );
		self::assertSame( $answers[0], $answers[1] );
	}

	public function test_the_right_details_lead_to_the_orders_own_link(): void {
		$order = $this->order( 41 );
		self::assertSame( $this->links->url_for( $order ), $this->page()->find( '41', '0244123456', '10.0.0.1' ) );
	}

	public function test_nothing_is_printed_on_another_page_or_while_switched_off(): void {
		$GLOBALS['cetech_de_test_current_page'] = 5;
		self::assertSame( '', $this->page()->render() );

		$GLOBALS['cetech_de_test_current_page'] = self::PAGE;
		$this->flags->set( 'enable_delivery_status_page', false );
		self::assertSame( '', $this->page()->render() );
	}

	public function test_whatsapp_is_offered_only_when_connected_and_can_always_be_stopped(): void {
		$order = $this->order( 41 );
		self::assertStringNotContainsString( 'WhatsApp', $this->show( $order, $this->whatsapp( false ) ) );

		$settings = $this->whatsapp();
		$page     = $this->page( $settings );
		$page->open( 41, $this->secret( $order ) );
		self::assertStringContainsString( 'value="start"', $page->render() );

		$page->answer_whatsapp( 'something else' );
		self::assertFalse( WhatsAppConsent::given( $order ) );
		$page->answer_whatsapp( 'start' );
		self::assertTrue( WhatsAppConsent::given( $order ) );
		self::assertStringContainsString( 'value="stop"', $page->render() );

		$settings->save( '', '', '' );
		$page->answer_whatsapp( 'stop' );
		self::assertFalse( WhatsAppConsent::given( $order ) );
		$page->answer_whatsapp( 'start' );
		self::assertFalse( WhatsAppConsent::given( $order ), 'Not connected any more.' );
	}

	public function test_only_the_customers_order_emails_carry_the_link(): void {
		$order = $this->order( 41 );
		$print = function ( bool $to_staff, bool $plain, string $id ) use ( $order ): string {
			ob_start();
			$this->page()->render_email_link( $order, $to_staff, $plain, (object) [ 'id' => $id ] );

			return (string) ob_get_clean();
		};

		self::assertStringContainsString( '<a href=', $print( false, false, 'customer_processing_order' ) );
		self::assertStringContainsString( $this->links->url_for( $order ), $print( false, true, 'customer_on_hold_order' ) );
		self::assertSame( '', $print( true, false, 'new_order' ) );
		self::assertSame( '', $print( false, false, 'customer_refunded_order' ) );
	}

	private function show( \WC_Order $order, ?WhatsAppSettings $whatsapp = null ): string {
		$page = $this->page( $whatsapp );
		$page->open( $order->get_id(), $this->secret( $order ) );

		return $page->render();
	}

	private function secret( \WC_Order $order ): string {
		parse_str( (string) parse_url( $this->links->url_for( $order ), PHP_URL_QUERY ), $query );

		return (string) $query['delivery_key'];
	}

	private function page( ?WhatsAppSettings $whatsapp = null ): DeliveryStatusPage {
		$query = new CustomerShipmentQuery( $this->flags, $this->shipments );

		return new DeliveryStatusPage(
			$this->links,
			new DeliveryStatusLookup( $this->links, $this->shipments ),
			$query,
			new CustomerShipmentRenderer( $this->flags, new Requirements(), $query ),
			$whatsapp ?? new WhatsAppSettings( $this->flags )
		);
	}
}
