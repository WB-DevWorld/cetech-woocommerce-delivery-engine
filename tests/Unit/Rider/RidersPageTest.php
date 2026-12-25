<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Rider;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\Rider\RidersPage;

final class RidersPageTest extends RiderTestCase {

	private RidersPage $page;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_caps']       = [ 'manage_shipments' => true ];
		$GLOBALS['cetech_de_test_is_admin']   = true;
		$GLOBALS['cetech_de_test_logged_in']  = true;
		$GLOBALS['cetech_de_test_user_id']    = 9;
		$GLOBALS['cetech_de_test_transients'] = [];
		$this->page                           = new RidersPage( $this->riders, $this->links, $this->service, $this->shipments, $this->workspace, new AdminActionHandler( new AdminNoticeService() ) );
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array{type: string, message: string}
	 */
	private function post( string $do, array $fields = [], ?string $nonce = null ): array {
		$GLOBALS['cetech_de_test_transients'] = [];
		$_POST                                = $fields + [ 'cetech_de_action' => 'cetech_de_riders', 'cetech_de_nonce' => $nonce ?? 'test-nonce-cetech_de_riders', 'do' => $do ];
		try {
			$this->page->handle_actions();
			self::fail( 'It should end in a redirect.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'cetech_de_test_redirect', $error->getMessage() );
		}
		$notice = get_transient( ( new \ReflectionClassConstant( AdminNoticeService::class, 'TRANSIENT_PREFIX' ) )->getValue() . '9' );
		self::assertIsArray( $notice );

		return $notice;
	}

	private function render( int $rider = 0 ): string {
		$_GET = 0 === $rider ? [] : [ 'rider' => (string) $rider ];
		ob_start();
		try {
			$this->page->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function panel( Shipment $shipment ): string {
		ob_start();
		$this->page->render_shipment_panel( $shipment );

		return (string) ob_get_clean();
	}

	public function test_without_the_right_or_a_valid_form_nothing_changes(): void {
		$shipment = $this->delivery( 1, null );
		$fields   = [ 'rider_id' => (string) $this->kofi, 'shipment_ids' => [ (string) $shipment->id ] ];
		self::assertSame( 'error', $this->post( 'assign', $fields, 'wrong' )['type'] );
		$GLOBALS['cetech_de_test_caps'] = [ 'view_delivery_engine' => true ];
		self::assertSame( 'error', $this->post( 'assign', $fields )['type'] );
		self::assertSame( '', $this->panel( $shipment ) );
		self::assertNull( $this->riders->delivery( $shipment->id ) );
	}

	public function test_deliveries_are_given_but_never_pickups_or_finished_ones(): void {
		$open   = $this->delivery( 1, null, ShipmentStatus::AwaitingFulfilment );
		$pickup = $this->delivery( 2, null, ShipmentStatus::ReadyForCollection, choice: 'store_pickup' );
		$done   = $this->delivery( 3, null, ShipmentStatus::Delivered, delivered_at: '2026-12-25 08:00:00' );
		$notice = $this->post( 'assign', [ 'rider_id' => (string) $this->kofi, 'shipment_ids' => array_map( static fn ( Shipment $s ): string => (string) $s->id, [ $open, $pickup, $done ] ) ] );

		self::assertSame( 'success', $notice['type'] );
		self::assertStringContainsString( '2 were not given', $notice['message'] );
		self::assertSame( [ $open->id ], array_keys( $this->riders->deliveries_of( $this->kofi, 10 ) ) );
	}

	public function test_an_inactive_or_unknown_rider_gets_nothing(): void {
		$shipment = $this->delivery( 1, null );
		$this->riders->update( $this->kofi, 'Kofi', '', false );
		foreach ( [ $this->kofi, 0, 99 ] as $id ) {
			self::assertSame( 'error', $this->post( 'assign', [ 'rider_id' => (string) $id, 'shipment_ids' => [ (string) $shipment->id ] ] )['type'] );
		}
		self::assertNull( $this->riders->delivery( $shipment->id ) );
	}

	public function test_a_link_is_made_shown_and_stopped(): void {
		self::assertStringNotContainsString( 'cetech_de_rider=', $this->render( $this->kofi ) );
		$this->post( 'link', [ 'rider_id' => (string) $this->kofi, 'days' => '7' ] );
		$html = $this->render( $this->kofi );
		self::assertStringContainsString( 'cetech_de_rider=' . $this->kofi . '.1.', $html );
		self::assertStringContainsString( 'https://wa.me/233240000001', $html );
		self::assertStringNotContainsString( 'cetech_de_rider=', $this->render(), 'The list of riders does not show links.' );

		$this->post( 'stop_link', [ 'rider_id' => (string) $this->kofi ] );
		self::assertNull( $this->links->url( $this->rider( $this->kofi ) ) );
	}

	public function test_cash_is_corrected_and_marked_as_received_once(): void {
		$shipment = $this->delivery( 1, $this->kofi );
		$this->service->delivered( $this->rider( $this->kofi ), $shipment->id, '200', '250.00' );
		self::assertStringContainsString( 'GHS 50.00 too little', $this->render( $this->kofi ) );

		$cash = [ 'rider_id' => (string) $this->kofi, 'shipment_id' => (string) $shipment->id ];
		self::assertSame( 'error', $this->post( 'correct', $cash + [ 'amount' => '251' ] )['type'] );
		self::assertSame( 'error', $this->post( 'correct', [ 'rider_id' => (string) $this->esi ] + $cash + [ 'amount' => '1' ] )['type'] );
		self::assertSame( 'success', $this->post( 'correct', $cash + [ 'amount' => '250' ] )['type'] );

		$hand_in = [ 'rider_id' => (string) $this->kofi ];
		self::assertSame( 'error', $this->post( 'hand_in', $hand_in + [ 'amounts' => [ $shipment->id => '200.00' ] ] )['type'], 'The amount staff saw is old.' );
		self::assertSame( 'success', $this->post( 'hand_in', $hand_in + [ 'amounts' => [ $shipment->id => '250.00' ] ] )['type'] );
		self::assertSame( 'error', $this->post( 'hand_in', $hand_in + [ 'amounts' => [ $shipment->id => '250.00' ] ] )['type'] );
		self::assertSame( [], $this->service->cash_held( $this->rider( $this->kofi ) ) );
		self::assertSame( 'error', $this->post( 'take_back', $cash )['type'] );
		self::assertSame( 'processing', $GLOBALS['cetech_de_test_wc_orders'][1]->get_status() );
		self::assertStringContainsString( 'Received by the shop.', $this->panel( $shipment ) );
	}

	public function test_the_shipment_page_offers_a_rider_and_says_who_has_it(): void {
		$free = $this->delivery( 1, null );
		self::assertStringContainsString( 'Give to this rider', $this->panel( $free ) );
		$this->riders->assign( $free->id, $this->esi, 9 );
		self::assertStringContainsString( '>Esi</a>', $this->panel( $free ) );
		self::assertSame( '', $this->panel( $this->delivery( 2, null, ShipmentStatus::ReadyForCollection, choice: 'store_pickup' ) ) );
	}

	public function test_names_are_required_and_escaped(): void {
		self::assertSame( 'error', $this->post( 'add', [ 'rider_name' => ' ' ] )['type'] );
		self::assertSame( 'error', $this->post( 'add', [ 'rider_name' => str_repeat( 'a', 101 ) ] )['type'] );
		$id = $this->riders->add( '<b>Yaw</b>', '"><i>' );
		foreach ( [ $this->render(), $this->render( $id ) ] as $html ) {
			self::assertStringNotContainsString( '<b>Yaw', $html );
			self::assertStringNotContainsString( '"><i>', $html );
		}
	}
}
