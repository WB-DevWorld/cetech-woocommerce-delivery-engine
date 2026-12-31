<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnRefund;
use CetechDeliveryEngine\Application\Returns\ReturnRefused;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ItemCondition;
use CetechDeliveryEngine\Domain\Returns\ReturnOutcome;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;

/** Money goes back once, in the amount that a person confirmed. */
final class ReturnRefundTest extends ReturnTestCase {

	private ReturnRefund $refunds;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/stubs/woocommerce-gateway-stub.php';
		require_once dirname( __DIR__, 2 ) . '/Support/Rest/wordpress-rest-stubs.php';
		require_once dirname( __DIR__, 2 ) . '/Support/Returns/wc-refund-stubs.php';
		$GLOBALS['cetech_de_test_refunds'] = [];
		unset( $GLOBALS['cetech_de_test_refund_answer'] );
		$this->refunds = new ReturnRefund( $this->service );
	}

	/** Two drills for 100.01 with 15.00 tax and a ladder for 80, delivery 30: both drills came back. */
	private function arrived( string $paid_with = 'paystack' ): GoodsReturn {
		$shipment = $this->shipment(
			order: [
				'date_paid'      => new \DateTimeImmutable( '2026-12-18' ),
				'payment_method' => $paid_with,
				'total'          => '225.01',
				'items'          => [
					self::DRILL  => new WC_Order_Item_Product( [ 'id' => self::DRILL, 'quantity' => 2, 'total' => '100.01', 'taxes' => [ 3 => '15.00' ] ] ),
					self::LADDER => new WC_Order_Item_Product( [ 'id' => self::LADDER, 'quantity' => 1, 'total' => '80.00' ] ),
				],
				'shipping_items' => [ 80 => new WC_Order_Item_Shipping( [ 'id' => 80, 'total' => '30.00' ] ) ],
			]
		);
		$return   = $this->record( $shipment, [ self::DRILL => 2 ] );

		return $this->service->arrived( $return->id, 1, [ self::DRILL => 2 ], [ self::DRILL => ItemCondition::Good ] );
	}

	private function order(): WC_Order {
		return $GLOBALS['cetech_de_test_wc_orders'][7];
	}

	public function test_the_amount_is_what_was_paid_for_these_pieces(): void {
		$return = $this->arrived();
		self::assertSame( [ self::DRILL => 2 ], $this->refunds->refundable( $return, $this->order() ) );
		self::assertSame( '57.51', $this->refunds->plan( $return, $this->order(), [ self::DRILL => 1 ], false )['amount'] );
		self::assertSame( '115.01', $this->refunds->plan( $return, $this->order(), [ self::DRILL => 2 ], false )['amount'] );
		self::assertSame( '145.01', $this->refunds->plan( $return, $this->order(), [ self::DRILL => 2 ], true )['amount'] );
		foreach ( [ [ self::DRILL => 3 ], [ self::LADDER => 1 ], [] ] as $too_much ) {
			$this->assert_refused( ReturnRefused::REFUND_AMOUNT, fn () => $this->refunds->plan( $return, $this->order(), $too_much, false ) );
		}
		$this->order()->set_refunded_qty( self::DRILL, -1 );
		self::assertSame( [ self::DRILL => 1 ], $this->refunds->refundable( $return, $this->order() ) );
	}

	public function test_a_second_press_pays_nothing(): void {
		$return = $this->arrived();
		$pay    = fn (): GoodsReturn => $this->refunds->pay( $return->id, $return->revision, [ self::DRILL => 2 ], false, '115.01', true, true );
		$done   = $pay();
		self::assertSame( [ ReturnStatus::Completed, ReturnOutcome::Refunded, 900 ], [ $done->status, $done->outcome, $done->refund_id ] );
		$this->assert_refused( ReturnRefused::CHANGED, $pay );
		self::assertCount( 1, $GLOBALS['cetech_de_test_refunds'] );
		self::assertSame( [ '115.01', 7, true, true ], array_values( array_intersect_key( $GLOBALS['cetech_de_test_refunds'][0], array_flip( [ 'amount', 'order_id', 'refund_payment', 'restock_items' ] ) ) ) );
	}

	public function test_another_amount_than_the_one_on_the_button_is_refused(): void {
		$return = $this->arrived();
		$this->assert_refused( ReturnRefused::REFUND_AMOUNT, fn () => $this->refunds->pay( $return->id, $return->revision, [ self::DRILL => 2 ], false, '115.00', true, true ) );
		self::assertSame( [], $GLOBALS['cetech_de_test_refunds'] );
	}

	public function test_a_method_that_cannot_send_money_only_records(): void {
		$return = $this->arrived( 'cetech_momo' );
		self::assertFalse( ReturnRefund::pays_back_itself( $this->order() ) );
		$this->assert_refused( ReturnRefused::REFUND_AMOUNT, fn () => $this->refunds->pay( $return->id, $return->revision, [ self::DRILL => 2 ], false, '115.01', true, false ) );
		$this->refunds->pay( $return->id, $return->revision + 1, [ self::DRILL => 2 ], false, '115.01', false, false );
		self::assertFalse( $GLOBALS['cetech_de_test_refunds'][0]['refund_payment'] );
	}

	public function test_a_refund_that_fails_leaves_the_return_open_and_says_why(): void {
		$return = $this->arrived();
		$GLOBALS['cetech_de_test_refund_answer'] = new \WP_Error( 'error', 'No <b>balance</b>' );
		try {
			$this->refunds->pay( $return->id, $return->revision, [ self::DRILL => 2 ], false, '115.01', true, true );
			self::fail( 'It should be refused.' );
		} catch ( ReturnRefused $refused ) {
			self::assertSame( [ ReturnRefused::REFUND_FAILED, 'No balance' ], [ $refused->reason, $refused->detail ] );
		}
		self::assertSame( ReturnStatus::Received, $this->returns->find( $return->id )?->status );
	}
}
