<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnRefused;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Returns\ItemCondition;
use CetechDeliveryEngine\Domain\Returns\ReturnOutcome;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;

final class ReturnServiceTest extends ReturnTestCase {

	public function test_a_return_goes_from_recorded_to_refunded_and_touches_nothing_else(): void {
		$shipment = $this->shipment();
		$return   = $this->record( $shipment, [ self::DRILL => 2 ], to_staff: 'Call Ama first' );
		self::assertSame( [ ReturnStatus::Expected, 7, $shipment->id, 9, '2026-12-25 09:00:00' ], [ $return->status, $return->order_id, $return->shipment_id, $return->created_by, $return->created_at ] );

		$return = $this->service->move( $return->id, $return->revision, ReturnStatus::OnTheWay );
		$return = $this->service->arrived( $return->id, $return->revision, [ self::DRILL => 1 ], [ self::DRILL => ItemCondition::Damaged ] );
		self::assertSame( [ ReturnStatus::Received, 1, ItemCondition::Damaged, '2026-12-25 09:00:00' ], [ $return->status, $return->items[0]->received, $return->items[0]->condition, $return->received_at ] );

		$this->assert_refused( ReturnRefused::REFUND_REQUIRED, fn () => $this->service->finish( $return->id, $return->revision, ReturnOutcome::Refunded, 0 ) );
		$this->assert_refused( ReturnRefused::REFUND_REQUIRED, fn () => $this->service->finish( $return->id, $return->revision, ReturnOutcome::Refunded, 55 ) );
		$order = $GLOBALS['cetech_de_test_wc_orders'][7];
		$order->set_refunds( [ new \WC_Order_Refund( [ 'id' => 55, 'amount' => '100.00' ] ) ] );
		$return = $this->service->finish( $return->id, $return->revision, ReturnOutcome::Refunded, 55 );
		self::assertSame( [ ReturnStatus::Completed, ReturnOutcome::Refunded, 55, '2026-12-25 09:00:00' ], [ $return->status, $return->outcome, $return->refund_id, $return->closed_at ] );

		self::assertSame( [ 'completed', '250.00' ], [ $order->get_status(), $order->get_total() ] );
		self::assertSame( ShipmentStatus::Delivered, $this->shipments->findById( $shipment->id )?->status );
		self::assertSame( [ 'Return R-1 recorded: Arrived damaged.', 'Return R-1: On the way back.', 'Return R-1: Arrived at the shop.', 'Return R-1: Money given back.' ], $this->order_notes(), 'Order notes outlive an erase request, so they hold no staff or customer text.' );
	}

	public function test_goods_that_never_left_the_shop_cannot_come_back(): void {
		foreach ( [ ShipmentStatus::AwaitingFulfilment, ShipmentStatus::Processing, ShipmentStatus::Delayed, ShipmentStatus::Cancelled ] as $status ) {
			$this->setUp();
			$shipment = $this->shipment( $status, delivered_at: null );
			$this->assert_refused( ReturnRefused::NOT_SENT_YET, fn () => $this->record( $shipment ) );
		}
		$this->assert_refused( ReturnRefused::NOT_FOUND, fn () => $this->service->record( 999, ReturnReason::Other->value, \CetechDeliveryEngine\Domain\Returns\ReturnMethod::CustomerBrings->value, ReturnPayer::Undecided, [ 1 => 1 ], '', '', 9 ) );
	}

	public function test_never_more_comes_back_than_was_sent(): void {
		$shipment = $this->shipment();
		$this->assert_refused( ReturnRefused::TOO_MANY, fn () => $this->record( $shipment, [ self::DRILL => 3 ] ) );
		$this->assert_refused( ReturnRefused::NO_ITEMS, fn () => $this->record( $shipment, [] ) );
		$this->assert_refused( ReturnRefused::NO_ITEMS, fn () => $this->record( $shipment, [ self::DRILL => 0 ] ) );
		$this->assert_refused( ReturnRefused::NO_ITEMS, fn () => $this->record( $shipment, [ self::DRILL => 1, 999 => 1 ] ) );

		$first = $this->record( $shipment, [ self::DRILL => 2 ] );
		self::assertSame( [ self::LADDER ], array_keys( $this->service->returnable( $shipment ) ) );
		$this->assert_refused( ReturnRefused::TOO_MANY, fn () => $this->record( $shipment, [ self::DRILL => 1 ] ) );

		// One of the two never arrived, so that one can still come back in another return.
		$this->service->arrived( $first->id, $first->revision, [ self::DRILL => 1 ], [ self::DRILL => ItemCondition::Good ] );
		self::assertSame( 1, $this->service->returnable( $shipment )[ self::DRILL ]['left'] );
		$second = $this->record( $shipment, [ self::DRILL => 1 ] );
		$this->service->move( $second->id, $second->revision, ReturnStatus::Cancelled );
		self::assertSame( 1, $this->service->returnable( $shipment )[ self::DRILL ]['left'], 'A cancelled return takes nothing.' );
	}

	public function test_arrival_needs_every_count_and_the_condition_of_what_came(): void {
		$return = $this->record( $this->shipment(), [ self::DRILL => 2, self::LADDER => 1 ] );
		$good   = ItemCondition::Good;
		foreach ( [ [ [ self::DRILL => 1 ], [ self::DRILL => $good ] ], [ [ self::DRILL => 3, self::LADDER => 0 ], [ self::DRILL => $good ] ], [ [ self::DRILL => 1, self::LADDER => 1 ], [ self::DRILL => $good ] ] ] as [ $counts, $conditions ] ) {
			$this->assert_refused( ReturnRefused::INCOMPLETE, fn () => $this->service->arrived( $return->id, $return->revision, $counts, $conditions ) );
		}
		$this->assert_refused( ReturnRefused::NO_ITEMS, fn () => $this->service->arrived( $return->id, $return->revision, [ self::DRILL => 0, self::LADDER => 0 ], [] ) );
		$return = $this->service->arrived( $return->id, $return->revision, [ self::DRILL => 2, self::LADDER => 0 ], [ self::DRILL => $good, self::LADDER => $good ] );
		self::assertNull( $return->items[1]->condition );
	}

	public function test_a_wrong_arrival_is_taken_back_and_a_closed_return_stays_closed(): void {
		$return = $this->record( $this->shipment() );
		$return = $this->service->arrived( $return->id, $return->revision, [ self::DRILL => 1 ], [ self::DRILL => ItemCondition::Good ] );
		$return = $this->service->move( $return->id, $return->revision, ReturnStatus::Expected );
		self::assertSame( [ ReturnStatus::Expected, null, null, null ], [ $return->status, $return->received_at, $return->items[0]->received, $return->items[0]->condition ] );
		$this->assert_refused( ReturnRefused::NOT_POSSIBLE, fn () => $this->service->finish( $return->id, $return->revision, ReturnOutcome::Replaced, 0 ) );
		$this->assert_refused( ReturnRefused::NOT_POSSIBLE, fn () => $this->service->move( $return->id, $return->revision, ReturnStatus::Completed ) );

		$return = $this->service->move( $return->id, $return->revision, ReturnStatus::Cancelled );
		self::assertNotNull( $return->closed_at );
		$this->assert_refused( ReturnRefused::NOT_POSSIBLE, fn () => $this->service->move( $return->id, $return->revision, ReturnStatus::OnTheWay ) );
	}

	public function test_an_arrival_is_not_taken_back_when_the_missing_goods_are_in_another_return(): void {
		$shipment = $this->shipment();
		$first    = $this->record( $shipment, [ self::DRILL => 2 ] );
		$first    = $this->service->arrived( $first->id, $first->revision, [ self::DRILL => 1 ], [ self::DRILL => ItemCondition::Good ] );
		$second   = $this->record( $shipment, [ self::DRILL => 1 ] );
		$this->assert_refused( ReturnRefused::TOO_MANY, fn () => $this->service->move( $first->id, $first->revision, ReturnStatus::Expected ) );
		self::assertEquals( $first, $this->returns->find( $first->id ) );

		$this->service->move( $second->id, $second->revision, ReturnStatus::Cancelled );
		self::assertSame( ReturnStatus::Expected, $this->service->move( $first->id, $first->revision, ReturnStatus::Expected )->status );
	}

	public function test_a_page_that_is_out_of_date_changes_nothing(): void {
		$return = $this->record( $this->shipment() );
		$this->service->write_notes( $return->id, $return->revision, ReturnPayer::Customer, ' Bring the box too ', str_repeat( 'é', 1200 ) );
		$saved = $this->returns->find( $return->id );
		self::assertSame( [ 'Bring the box too', 1000, ReturnPayer::Customer ], [ $saved?->customer_note, mb_strlen( (string) $saved?->staff_note ), $saved?->payer ] );
		$this->assert_refused( ReturnRefused::CHANGED, fn () => $this->service->write_notes( $return->id, $return->revision, ReturnPayer::Shop, '', '' ) );
		$this->assert_refused( ReturnRefused::CHANGED, fn () => $this->service->move( $return->id, $return->revision, ReturnStatus::Cancelled ) );
	}

	public function test_a_refund_is_only_named_when_money_was_given_back(): void {
		$return = $this->record( $this->shipment() );
		$GLOBALS['cetech_de_test_wc_orders'][7]->set_refunds( [ new \WC_Order_Refund( [ 'id' => 55 ] ) ] );
		$return = $this->service->arrived( $return->id, $return->revision, [ self::DRILL => 1 ], [ self::DRILL => ItemCondition::Good ] );
		self::assertNull( $this->service->finish( $return->id, $return->revision, ReturnOutcome::Replaced, 55 )->refund_id );
	}

	public function test_the_days_count_from_when_the_customer_got_the_goods(): void {
		self::assertSame( '2026-12-20 10:00:00', $this->service->customer_received_at( $this->shipment() )?->format( 'Y-m-d H:i:s' ) );
		$this->setUp();
		self::assertNull( $this->service->customer_received_at( $this->shipment( ShipmentStatus::FailedAttempt, delivered_at: null ) ) );
	}
}
