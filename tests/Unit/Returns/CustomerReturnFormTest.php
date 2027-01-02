<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\Returns\ReturnPolicy;
use CetechDeliveryEngine\Application\Returns\ReturnRequests;
use CetechDeliveryEngine\Application\Shipment\ContactNumber;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Presentation\Frontend\CustomerReturnForm;
use CetechDeliveryEngine\Presentation\Frontend\CustomerReturnsRenderer;

final class CustomerReturnFormTest extends ReturnTestCase {

	private CustomerReturnForm $form;

	private Shipment $shipment;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_is_view_order'] = true;
		$GLOBALS['cetech_de_test_logged_in']     = true;
		$GLOBALS['cetech_de_test_user_id']       = 5;
		$GLOBALS['cetech_de_test_query_vars']    = [ 'view-order' => '7' ];
		$requests   = new ReturnRequests( $this->service, $this->returns, $this->shipments, $this->policies, fn (): \DateTimeImmutable => $this->now );
		$this->form = new CustomerReturnForm( $requests, $this->policies, new DeliveryStatusLinks() );
		$this->policies->save( new ReturnPolicy( 7, true, excluded: 'cut <i>cable</i>' ), 1, 9 );
		( new ContactNumber() )->save( '030 000 0000' );
		$this->shipment = $this->shipment( order: [ 'customer_id' => 5, 'date_created' => new \DateTimeImmutable( '2026-12-18' ) ] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_is_view_order'], $GLOBALS['cetech_de_test_query_vars'] );
		$GLOBALS['cetech_de_test_user_id'] = 0;
		parent::tearDown();
	}

	private function html(): string {
		ob_start();
		( new CustomerReturnsRenderer( $this->returns, $this->policies, form: $this->form ) )->render( $GLOBALS['cetech_de_test_wc_orders'][7] );

		return (string) ob_get_clean();
	}

	/** @param array<string, mixed> $change */
	private function send( array $change = [] ): bool {
		$_POST = $change + [ 'cetech_de_return_request' => (string) $this->shipment->id, '_wpnonce' => 'test-nonce-cetech_de_return_request7', 'cetech_de_return_items' => [ self::DRILL => '1' ], 'cetech_de_return_reason' => 'faulty', 'cetech_de_return_words' => 'No <b>sound</b>' ];
		try {
			$this->form->handle_view_order();
		} catch ( \RuntimeException $redirect ) {
			self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );

			return true;
		}

		return false;
	}

	public function test_the_owner_sends_a_request_once(): void {
		$html = $this->html();
		self::assertStringContainsString( 'Request a return', $html );
		self::assertStringContainsString( 'cut &lt;i&gt;cable', $html );
		self::assertStringNotContainsString( 'To ask for a return, call', $html );
		self::assertTrue( $this->send() );
		self::assertSame( ReturnStatus::Requested, $this->returns->find( 1 )?->status );
		self::assertFalse( $this->send(), 'A second press.' );
		self::assertCount( 1, $this->returns->for_order( 7 ) );
		$this->setUpForm();
		$html = $this->html();
		self::assertStringContainsString( 'We are looking at your request', $html );
		self::assertStringNotContainsString( 'Send my request', $html );
		self::assertStringContainsString( 'To ask for a return, call', $html );
	}

	private function setUpForm(): void {
		$_POST      = [];
		$this->form = new CustomerReturnForm( new ReturnRequests( $this->service, $this->returns, $this->shipments, $this->policies, fn (): \DateTimeImmutable => $this->now ), $this->policies, new DeliveryStatusLinks() );
	}

	public function test_what_is_missing_is_said_and_what_was_typed_stays(): void {
		self::assertFalse( $this->send( [ 'cetech_de_return_items' => [ self::DRILL => '0', self::LADDER => 'x' ] ] ) );
		$html = $this->html();
		self::assertStringContainsString( 'Enter how many you want to return', $html );
		self::assertStringContainsString( '<details class="cetech-de-return-request" open>', $html );
		self::assertStringNotContainsString( '<b>sound', $html );
		self::assertFalse( $this->send( [ 'cetech_de_return_reason' => '' ] ) );
		self::assertStringContainsString( 'Choose why', $this->html() );
	}

	public function test_nobody_else_and_no_old_page_can_ask(): void {
		self::assertFalse( $this->send( [ '_wpnonce' => 'old' ] ) );
		$GLOBALS['cetech_de_test_user_id'] = 6;
		self::assertFalse( $this->send() );
		self::assertStringNotContainsString( 'Send my request', $this->html() );
		$GLOBALS['cetech_de_test_user_id'] = 5;
		$GLOBALS['cetech_de_test_logged_in'] = false;
		self::assertFalse( $this->send() );
		self::assertSame( [], $this->returns->for_order( 7 ) );
	}
}
