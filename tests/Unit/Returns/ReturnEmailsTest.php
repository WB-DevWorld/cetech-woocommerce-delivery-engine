<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\Returns\ReturnService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\ReturnsModule;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ItemCondition;
use CetechDeliveryEngine\Domain\Returns\ReturnOutcome;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Presentation\Email\Returns\ReturnRequestedEmail;
use CetechDeliveryEngine\Presentation\Email\Returns\ReturnUpdateEmail;

final class ReturnEmailsTest extends ReturnTestCase {

	private FeatureFlags $flags;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_sent_emails']     = [];
		$GLOBALS['cetech_de_test_disabled_emails'] = [];
		update_option( 'admin_email', 'shop@example.test' );
		$this->flags = new FeatureFlags();
		new ReturnUpdateEmail( $this->returns, $this->flags, new DeliveryStatusLinks( $this->flags ) );
		new ReturnRequestedEmail( $this->returns );
		// WooCommerce's mailer turns the action into its "_notification" twin.
		add_action( ReturnService::STEP_ACTION, static fn ( int $id, string $step ) => do_action( ReturnService::STEP_ACTION . '_notification', $id, $step ), 10, 2 );
	}

	/** @return list<array{to: string, subject: string, message: string}> */
	private function sent(): array {
		$sent                                  = $GLOBALS['cetech_de_test_sent_emails'];
		$GLOBALS['cetech_de_test_sent_emails'] = [];

		return $sent;
	}

	private function asked(): GoodsReturn {
		$shipment = $this->shipment( order: [ 'billing_email' => 'ama@example.test', 'billing_first_name' => 'Ama', 'customer_id' => 5 ] );

		return $this->service->ask( $GLOBALS['cetech_de_test_wc_orders'][7], $shipment->id, 'faulty', ReturnPayer::Shop, [ self::DRILL => 1 ], 'No <b>sound</b>' );
	}

	public function test_the_customer_hears_of_each_step_and_the_shop_of_the_request(): void {
		$return = $this->asked();
		$sent   = $this->sent();
		self::assertSame( [ 'ama@example.test', 'shop@example.test' ], array_column( $sent, 'to' ) );
		self::assertSame( 'Return R-1 for order 7: we have your request', $sent[0]['subject'] );
		self::assertStringContainsString( 'Please keep the goods until we answer.', $sent[0]['message'] );
		self::assertStringContainsString( 'https://example.test/my-account/view-order/7/', $sent[0]['message'] );
		self::assertStringContainsString( 'No &lt;b&gt;sound', $sent[1]['message'] );

		$return = $this->service->accept( $return->id, 1, 'customer_brings', ReturnPayer::Shop, 'Until <u>six</u>', 'Looks used' );
		$return = $this->service->move( $return->id, 2, ReturnStatus::OnTheWay );
		$return = $this->service->arrived( $return->id, 3, [ self::DRILL => 1 ], [ self::DRILL => ItemCondition::Good ] );
		$this->service->finish( $return->id, 4, ReturnOutcome::Replaced, 0 );
		$sent = $this->sent();
		self::assertSame( [ 'accepted', 'on its way back', 'the goods arrived', 'finished' ], array_map( static fn ( array $email ): string => substr( $email['subject'], 24 ), $sent ) );
		self::assertStringContainsString( 'Please bring the goods to our shop.', $sent[0]['message'] );
		self::assertStringContainsString( 'Until &lt;u&gt;six', $sent[0]['message'] );
		self::assertStringContainsString( 'We replaced the goods.', $sent[3]['message'] );
		self::assertStringNotContainsString( 'Looks used', implode( '', array_column( $sent, 'message' ) ) );
	}

	public function test_a_refusal_carries_the_reason(): void {
		$this->service->refuse( $this->asked()->id, 1, 'It was used.', '' );
		$sent = $this->sent();
		self::assertStringContainsString( 'It was used.', $sent[2]['message'] );
		self::assertStringContainsString( 'We can’t accept your return.', $sent[2]['message'] );
	}

	public function test_while_the_switch_is_off_returns_recorded_by_staff_send_nothing(): void {
		$shipment = $this->shipment( order: [ 'billing_email' => 'ama@example.test' ] );
		$this->record( $shipment );
		self::assertSame( [], $this->sent() );
		$this->flags->set( ReturnsModule::REQUESTS_SWITCH, true );
		$this->record( $shipment );
		self::assertSame( [ 'ama@example.test' ], array_column( $this->sent(), 'to' ) );
		$this->record( $shipment, [ self::LADDER => 1 ], ReturnReason::DeliveryFailed );
		self::assertSame( [], $this->sent(), 'The delivery emails are about that.' );
	}

	public function test_an_email_sent_late_is_dropped_when_the_return_went_on(): void {
		$return = $this->asked();
		$this->service->refuse( $return->id, 1, 'Used', '' );
		$this->sent();
		do_action( ReturnService::STEP_ACTION, $return->id, ReturnStatus::Requested->value );
		self::assertSame( [], $this->sent() );
	}
}
