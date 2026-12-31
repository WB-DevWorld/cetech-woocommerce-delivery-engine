<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnPolicy;
use CetechDeliveryEngine\Application\Returns\ReturnRefund;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\Returns\ReturnRefundPanel;
use CetechDeliveryEngine\Presentation\Admin\Returns\ReturnsPage;

final class ReturnsPageTest extends ReturnTestCase {

	private ReturnsPage $page;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_caps']       = [ 'manage_shipments' => true ];
		$GLOBALS['cetech_de_test_is_admin']   = true;
		$GLOBALS['cetech_de_test_logged_in']  = true;
		$GLOBALS['cetech_de_test_user_id']    = 9;
		$GLOBALS['cetech_de_test_transients'] = [];
		$this->page                           = new ReturnsPage( $this->returns, $this->service, $this->policies, $this->shipments, new ShipmentWorkspaceQuery( $this->shipments ), new AdminActionHandler( new AdminNoticeService() ), new ReturnRefundPanel( new ReturnRefund( $this->service ) ) );
	}

	/** @param array<string, mixed> $fields */
	private function post( string $do, array $fields = [], string $action = 'cetech_de_returns', ?string $nonce = null ): string {
		$GLOBALS['cetech_de_test_transients'] = [];
		$_POST                                = $fields + [ 'cetech_de_action' => $action, 'cetech_de_nonce' => $nonce ?? 'test-nonce-' . $action, 'do' => $do ];
		try {
			$this->page->handle_actions();
			self::fail( 'It should end in a redirect.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'cetech_de_test_redirect', $error->getMessage() );
		}
		$notice = get_transient( ( new \ReflectionClassConstant( AdminNoticeService::class, 'TRANSIENT_PREFIX' ) )->getValue() . '9' );

		return (string) ( $notice['type'] ?? '' );
	}

	/** @param array<string, string> $get */
	private function render( array $get = [] ): string {
		$_GET = $get;
		ob_start();
		try {
			$this->page->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/** @return array<string, mixed> */
	private function form( int $shipment_id ): array {
		return [ 'shipment_id' => (string) $shipment_id, 'reason' => 'faulty', 'method' => 'shop_collects', 'payer' => 'policy', 'items' => [ self::DRILL => '1', self::LADDER => '0' ], 'customer_note' => 'We come on Monday', 'staff_note' => '<i>Gate</i>' ];
	}

	public function test_without_the_right_or_a_valid_form_nothing_changes(): void {
		$form = $this->form( $this->shipment()->id );
		self::assertSame( 'error', $this->post( 'record', $form, nonce: 'wrong' ) );
		$GLOBALS['cetech_de_test_caps'] = [ 'view_delivery_engine' => true ];
		self::assertSame( 'error', $this->post( 'record', $form ) );
		self::assertSame( 'error', $this->post( '', [ 'days' => '7' ], 'cetech_de_returns_policy' ) );
		self::assertSame( [], $this->returns->for_order( 7 ) );
		self::assertSame( 0, $this->policies->current()->days );
	}

	public function test_staff_record_follow_and_finish_a_return(): void {
		$this->policies->save( new ReturnPolicy( 7, true, ReturnPolicy::PAYER_BY_FAULT ), 1, 9 );
		$shipment = $this->shipment( order: [ 'date_created' => new \DateTimeImmutable( '2026-12-18' ) ] );
		self::assertSame( 'success', $this->post( 'record', $this->form( $shipment->id ) ) );
		$return = $this->returns->find( 1 );
		self::assertSame( [ ReturnReason::Faulty, ReturnPayer::Shop, 'We come on Monday' ], [ $return?->reason, $return?->payer, $return?->customer_note ] );

		self::assertSame( 'error', $this->post( 'arrived', [ 'return_id' => '1', 'revision' => '1', 'arrived' => [ self::DRILL => '1' ] ] ), 'The condition is missing.' );
		self::assertSame( 'error', $this->post( 'arrived', [ 'return_id' => '1', 'revision' => '1', 'arrived' => [ self::DRILL => '-1' ], 'condition' => [ self::DRILL => 'good' ] ] ) );
		self::assertSame( 'success', $this->post( 'arrived', [ 'return_id' => '1', 'revision' => '1', 'arrived' => [ self::DRILL => '1' ], 'condition' => [ self::DRILL => 'good' ] ] ) );
		self::assertSame( 'error', $this->post( 'finish', [ 'return_id' => '1', 'revision' => '1', 'outcome' => 'replaced' ] ), 'An old page.' );
		self::assertSame( 'error', $this->post( 'finish', [ 'return_id' => '1', 'revision' => '2', 'outcome' => '' ] ) );
		self::assertSame( 'success', $this->post( 'finish', [ 'return_id' => '1', 'revision' => '2', 'outcome' => 'replaced' ] ) );
		self::assertSame( ReturnStatus::Completed, $this->returns->find( 1 )?->status );
		self::assertStringContainsString( 'Return finished: Replaced with another item', $this->render() );
	}

	public function test_every_screen_escapes_what_people_typed(): void {
		$shipment = $this->shipment();
		$new      = $this->render( [ 'shipment' => (string) $shipment->id ] );
		$this->post( 'record', $this->form( $shipment->id ) );
		ob_start();
		$this->page->render_shipment_panel( $shipment );
		foreach ( [ $new, (string) ob_get_clean(), $this->render(), $this->render( [ 'return' => '1' ] ) ] as $html ) {
			self::assertStringContainsString( 'Drill &lt;b&gt;X', $html );
			self::assertStringNotContainsString( '<b>X', $html );
			self::assertStringNotContainsString( '<i>Gate', $html );
		}
	}

	public function test_a_failed_delivery_is_filled_in_and_goods_still_here_are_refused(): void {
		$shipment = $this->shipment( ShipmentStatus::ReturnedToStore, delivered_at: null );
		$html     = $this->render( [ 'shipment' => (string) $shipment->id ] );
		self::assertMatchesRegularExpression( '/value="delivery_failed"[^>]*selected/', $html );
		self::assertMatchesRegularExpression( '/name="items\[' . self::DRILL . '\]" value="2"/', $html );

		$this->setUp();
		$shipment = $this->shipment( ShipmentStatus::Processing, delivered_at: null );
		self::assertStringNotContainsString( '<form', $this->render( [ 'shipment' => (string) $shipment->id ] ) );
		ob_start();
		$this->page->render_shipment_panel( $shipment );
		self::assertSame( '', ob_get_clean() );
	}

	public function test_staff_are_told_that_the_days_are_over_but_may_go_on(): void {
		$this->policies->save( new ReturnPolicy( 7, true, '', 'cut cable' ), 1, 9 );
		$shipment = $this->shipment( order: [ 'date_created' => new \DateTimeImmutable( '2020-01-01' ) ], delivered_at: '2020-01-02 10:00:00' );
		$html     = $this->render( [ 'shipment' => (string) $shipment->id ] );
		self::assertStringContainsString( 'ended on 2020-01-09', $html );
		self::assertStringContainsString( 'cut cable', $html );
		self::assertStringContainsString( '<form', $html );
	}

	public function test_the_refund_rule_for_a_refused_station_price_is_shown_only_when_chosen(): void {
		$shipment = $this->shipment( ShipmentStatus::InTransit, [ 'date_created' => new \DateTimeImmutable( '2026-12-18' ) ], null );
		$this->record( $shipment, reason: ReturnReason::FeeRefused );
		self::assertStringNotContainsString( 'give back everything they paid', $this->render( [ 'return' => '1' ] ) );
		$this->policies->save( new ReturnPolicy( refund_all_if_fee_refused: true ), 1, 9 );
		self::assertStringContainsString( 'give back everything they paid', $this->render( [ 'return' => '1' ] ) );
	}

	public function test_only_settings_staff_change_the_policy(): void {
		self::assertStringNotContainsString( 'Save returns policy', $this->render() );
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true ];
		self::assertStringContainsString( 'No returns policy is shown to customers.', $this->render() );
		self::assertSame( 'success', $this->post( '', [ 'days' => '7', 'change_of_mind' => '1', 'payer' => 'by_fault', 'excluded' => 'cut cable', 'policy_text' => '' ], 'cetech_de_returns_policy' ) );
		self::assertSame( [ 7, true, 'by_fault', 'cut cable', '', false ], array_values( $this->policies->current()->to_array() ) );
	}

	public function test_only_settings_staff_edit_the_lists_and_staff_choose_from_them(): void {
		$lists = [
			'reasons' => [ [ 'key' => 'other', 'words' => 'Other reason' ], [ 'key' => '', 'kind' => 'damaged', 'words' => 'Rusty "top"', 'offered' => '1' ] ],
			'methods' => [ [ 'key' => 'shop_collects', 'words' => 'We fetch it', 'offered' => '1', 'customer_words' => 'Stay at home' ] ],
		];
		self::assertSame( 'error', $this->post( '', $lists, 'cetech_de_return_choices' ) );
		self::assertStringNotContainsString( 'Save the lists', $this->render() );
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_shipments' => true, 'manage_delivery_settings' => true ];
		self::assertSame( 'success', $this->post( '', $lists, 'cetech_de_return_choices' ) );
		self::assertSame( 'error', $this->post( '', [ 'reasons' => [ [ 'key' => '', 'kind' => '', 'words' => 'X' ] ] ], 'cetech_de_return_choices' ) );
		$html = $this->render();
		self::assertStringContainsString( 'value="Rusty &quot;top&quot;"', $html );
		self::assertStringContainsString( 'Stay at home</textarea>', $html );

		$shipment = $this->shipment();
		$new      = $this->render( [ 'shipment' => (string) $shipment->id ] );
		self::assertStringContainsString( 'We fetch it</option>', $new );
		self::assertStringNotContainsString( 'value="other"', $new );
		self::assertSame( 'error', $this->post( 'record', [ 'reason' => 'other' ] + $this->form( $shipment->id ) ) );
		self::assertSame( 'success', $this->post( 'record', [ 'reason' => 'own_1' ] + $this->form( $shipment->id ) ) );
		self::assertStringContainsString( 'Rusty &quot;top&quot;', $this->render( [ 'return' => '1' ] ) );
	}

	private function requested(): int {
		require_once dirname( __DIR__, 2 ) . '/Support/Returns/wc-refund-stubs.php';
		$this->policies->save( new ReturnPolicy( 7, true, ReturnPolicy::PAYER_BY_FAULT ), 1, 9 );
		$shipment = $this->shipment( order: [ 'date_created' => new \DateTimeImmutable( '2026-12-18' ) ] );
		$order    = $GLOBALS['cetech_de_test_wc_orders'][7];

		return $this->service->ask( $order, $shipment->id, 'damaged', ReturnPayer::Shop, [ self::DRILL => 1 ], 'It <b>fell</b>' )->id;
	}

	public function test_staff_see_and_accept_a_customers_request(): void {
		$id = (string) $this->requested();
		self::assertStringContainsString( 'Requests from customers: accept or refuse', $this->render() );
		$html = $this->render( [ 'return' => $id ] );
		self::assertStringContainsString( 'It &lt;b&gt;fell&lt;/b&gt;', $html );
		self::assertStringContainsString( 'Accept the return', $html );
		self::assertStringNotContainsString( 'The goods arrived', $html );
		ob_start();
		$this->page->render_waiting_returns();
		self::assertStringContainsString( '1 customer asks for a return', (string) ob_get_clean() );

		self::assertSame( 'error', $this->post( 'accept', [ 'return_id' => $id, 'revision' => '1', 'payer' => 'shop' ] ), 'No way back chosen.' );
		self::assertSame( 'error', $this->post( 'refuse', [ 'return_id' => $id, 'revision' => '1' ] ), 'The customer must read why.' );
		self::assertSame( 'success', $this->post( 'accept', [ 'return_id' => $id, 'revision' => '1', 'method' => 'customer_brings', 'payer' => 'shop' ] ) );
		self::assertSame( [ ReturnStatus::Expected, 'customer_brings' ], [ $this->returns->find( (int) $id )?->status, $this->returns->find( (int) $id )?->method_key ] );
	}

	public function test_a_refused_request_says_so(): void {
		$id = (string) $this->requested();
		self::assertSame( 'success', $this->post( 'refuse', [ 'return_id' => $id, 'revision' => '1', 'customer_note' => 'It was used.' ] ) );
		self::assertStringContainsString( 'Request refused', $this->render( [ 'return' => $id ] ) );
	}

	public function test_a_refund_needs_the_right_to_refund_orders(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/Returns/wc-refund-stubs.php';
		$return = $this->record( $this->shipment( order: [ 'date_paid' => 'x' ] ) );
		$this->service->arrived( $return->id, 1, [ self::DRILL => 1 ], [ self::DRILL => \CetechDeliveryEngine\Domain\Returns\ItemCondition::Good ] );
		self::assertStringNotContainsString( 'Give money back', $this->render( [ 'return' => '1' ] ) );
		self::assertSame( 'error', $this->post( 'refund', [ 'return_id' => '1', 'revision' => '2', 'refund_by' => 'hand', 'refund_items' => [ self::DRILL => '1' ], 'refund_amount' => '100.00' ] ) );
		self::assertSame( ReturnStatus::Received, $this->returns->find( 1 )?->status );
	}
}
