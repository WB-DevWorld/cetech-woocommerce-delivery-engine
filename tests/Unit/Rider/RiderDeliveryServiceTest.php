<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Rider;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Application\Rider\RiderActionResult;
use CetechDeliveryEngine\Application\Rider\RiderDeliveryService;
use CetechDeliveryEngine\Application\Rider\RiderPayment;
use CetechDeliveryEngine\Application\Rider\RiderStop;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Order;

final class RiderDeliveryServiceTest extends RiderTestCase {

	/** @return array<string, list<int>> Order ids by state. */
	private function list( int $rider_id ): array {
		$out = [];
		foreach ( $this->service->stops( $this->rider( $rider_id ) ) as $stop ) {
			$out[ $stop->state ][] = $stop->shipment->order_id;
		}

		return $out;
	}

	public function test_each_rider_sees_only_their_own_deliveries(): void {
		$this->delivery( 1, $this->kofi );
		$this->delivery( 2, $this->esi );
		$this->delivery( 3, null );

		self::assertSame( [ 'open' => [ 1 ] ], $this->list( $this->kofi ) );
		self::assertSame( [ 'open' => [ 2 ] ], $this->list( $this->esi ) );
	}

	public function test_the_address_is_there_only_while_the_goods_are_on_the_way(): void {
		$this->delivery( 1, $this->kofi, ShipmentStatus::OutForDelivery );
		$this->delivery( 2, $this->kofi, ShipmentStatus::FailedAttempt );
		$this->delivery( 3, $this->kofi, ShipmentStatus::AwaitingFulfilment );
		$this->delivery( 4, $this->kofi, ShipmentStatus::Delayed );
		$this->delivery( 5, $this->kofi, ShipmentStatus::OutForDelivery, [ 'status' => 'cancelled' ] );
		$this->delivery( 6, $this->kofi, ShipmentStatus::Delivered, delivered_at: '2026-12-25 08:00:00' );
		$this->delivery( 7, $this->kofi, ShipmentStatus::Delivered, delivered_at: '2026-12-24 23:59:59' );
		$this->delivery( 8, $this->kofi, ShipmentStatus::Cancelled );
		$this->delivery( 9, $this->kofi, ShipmentStatus::ReadyForCollection, choice: 'store_pickup' );

		self::assertSame( [ 'open' => [ 1, 2 ], 'called_off' => [ 5 ], 'waiting' => [ 3, 4 ], 'done' => [ 6 ] ], $this->list( $this->kofi ) );
		foreach ( $this->service->stops( $this->rider( $this->kofi ) ) as $stop ) {
			self::assertSame( RiderStop::OPEN === $stop->state, null !== $stop->contact, (string) $stop->shipment->order_id );
			self::assertSame( RiderStop::OPEN === $stop->state, [] !== $stop->items );
		}
	}

	public function test_another_riders_delivery_answers_like_one_that_does_not_exist(): void {
		$theirs = $this->delivery( 1, $this->esi );
		$free   = $this->delivery( 2, null );
		$kofi   = $this->rider( $this->kofi );

		foreach ( [ $theirs->id, $free->id, 999, 0, -1 ] as $id ) {
			self::assertSame( RiderActionResult::NotYours, $this->service->start( $kofi, $id ) );
			self::assertSame( RiderActionResult::NotYours, $this->service->delivered( $kofi, $id, '250.00', '250.00' ) );
			self::assertSame( RiderActionResult::NotYours, $this->service->failed( $kofi, $id, 'no_answer', '' ) );
		}
		self::assertSame( ShipmentStatus::OutForDelivery, $this->saved_status( $theirs ) );
		self::assertNull( $this->riders->delivery( $theirs->id )?->cash_collected );
	}

	public function test_a_delivery_given_to_someone_else_is_gone_for_the_first_rider(): void {
		$shipment = $this->delivery( 1, $this->kofi );
		$this->riders->assign( $shipment->id, $this->esi, 9 );

		self::assertSame( [], $this->list( $this->kofi ) );
		self::assertSame( RiderActionResult::NotYours, $this->service->delivered( $this->rider( $this->kofi ), $shipment->id, '250', '250.00' ) );
	}

	public function test_starting_and_delivering_with_cash_is_recorded_but_the_order_is_not_touched(): void {
		$shipment = $this->delivery( 1, $this->kofi, ShipmentStatus::Dispatched );
		$kofi     = $this->rider( $this->kofi );

		self::assertSame( RiderActionResult::Started, $this->service->start( $kofi, $shipment->id ) );
		self::assertSame( ShipmentStatus::OutForDelivery, $this->saved_status( $shipment ) );
		self::assertSame( RiderActionResult::Delivered, $this->service->delivered( $kofi, $shipment->id, '200', '250.00' ) );
		self::assertSame( ShipmentStatus::Delivered, $this->saved_status( $shipment ) );

		$record = $this->riders->delivery( $shipment->id );
		self::assertSame( [ '250.00', '200.00', 'GHS', 50.0 ], [ $record?->cash_due, $record?->cash_collected, $record?->currency_code, $record?->short_by() ] );
		self::assertSame( [ 'GHS' => 200.0 ], $this->service->cash_held( $kofi ) );

		$order = $GLOBALS['cetech_de_test_wc_orders'][1];
		self::assertSame( [ 'processing', null ], [ $order->get_status(), $order->get_date_paid() ] );
		$notes = implode( '|', array_map( static fn ( object $event ): string => (string) $event->internal_note, $this->shipments->findEvents( $shipment->id ) ) );
		self::assertStringContainsString( 'Rider Kofi: delivered, collected 200.00 of 250.00 GHS in cash', $notes );
	}

	public function test_a_second_tap_changes_nothing(): void {
		$shipment = $this->delivery( 1, $this->kofi );
		$kofi     = $this->rider( $this->kofi );
		$this->service->delivered( $kofi, $shipment->id, '250', '250.00' );
		$events = count( $this->shipments->findEvents( $shipment->id ) );

		self::assertSame( RiderActionResult::Delivered, $this->service->delivered( $kofi, $shipment->id, '0', '250.00' ) );
		self::assertSame( '250.00', $this->riders->delivery( $shipment->id )?->cash_collected );
		self::assertCount( $events, $this->shipments->findEvents( $shipment->id ) );
	}

	#[DataProvider( 'refused_amounts' )]
	public function test_a_wrong_amount_or_an_old_screen_saves_nothing( string $typed, string $seen, RiderActionResult $expected ): void {
		$shipment = $this->delivery( 1, $this->kofi );

		self::assertSame( $expected, $this->service->delivered( $this->rider( $this->kofi ), $shipment->id, $typed, $seen ) );
		self::assertSame( ShipmentStatus::OutForDelivery, $this->saved_status( $shipment ) );
		self::assertNull( $this->riders->delivery( $shipment->id )?->cash_collected );
	}

	public static function refused_amounts(): array {
		return [
			'nothing typed' => [ '', '250.00', RiderActionResult::AmountMissing ],
			'words'         => [ 'all', '250.00', RiderActionResult::AmountMissing ],
			'negative'      => [ '-5', '250.00', RiderActionResult::AmountMissing ],
			'exponent'      => [ '2e2', '250.00', RiderActionResult::AmountMissing ],
			'too much'      => [ '250.01', '250.00', RiderActionResult::AmountTooHigh ],
			'old screen'    => [ '200', '200.00', RiderActionResult::AmountChanged ],
			'no screen'     => [ '250', '', RiderActionResult::AmountChanged ],
		];
	}

	public function test_amounts_are_read_the_way_people_write_them(): void {
		foreach ( [ '1200' => 1200.0, '1,200' => 1200.0, '1 200.50' => 1200.5, '1 200,50' => 1200.5, "1\u{00A0}200" => 1200.0, "12\u{202F}000" => 12000.0, '120,5' => 120.5, '1,200.50' => 1200.5, ' 0 ' => 0.0 ] as $typed => $amount ) {
			self::assertSame( $amount, RiderDeliveryService::parse_amount( (string) $typed ), (string) $typed );
		}
		foreach ( [ '1.200.300', '12,00,0', '1.234', '٣', '1200 GHS', '9999999999', '12 50', '1 2', '1200 50', '12 .50', '1  200', '1 200,500', '1,200 300', "12\xA0" ] as $typed ) {
			self::assertNull( RiderDeliveryService::parse_amount( $typed ), $typed );
		}
	}

	public function test_a_paid_order_needs_no_amount_and_an_unpaid_one_waits_for_the_shop(): void {
		$paid   = $this->delivery( 1, $this->kofi, order: [ 'payment_method' => 'paystack', 'date_paid' => '2026-12-24 10:00:00' ] );
		$unpaid = $this->delivery( 2, $this->kofi, order: [ 'payment_method' => 'bacs' ] );
		$free   = $this->delivery( 3, $this->kofi, order: [ 'total' => '0.00' ] );
		$kofi   = $this->rider( $this->kofi );

		self::assertSame( RiderActionResult::Delivered, $this->service->delivered( $kofi, $paid->id, '', '0.00' ) );
		self::assertSame( RiderActionResult::Delivered, $this->service->delivered( $kofi, $free->id, '', '0.00' ) );
		self::assertSame( RiderActionResult::AskShop, $this->service->delivered( $kofi, $unpaid->id, '250', '250.00' ) );
		self::assertSame( ShipmentStatus::OutForDelivery, $this->saved_status( $unpaid ) );
		self::assertSame( [], $this->service->cash_held( $kofi ) );
	}

	public function test_a_part_refund_lowers_the_amount(): void {
		$shipment = $this->delivery( 1, $this->kofi, order: [ 'total_refunded' => 50 ] );

		self::assertSame( 200.0, $this->service->stops( $this->rider( $this->kofi ) )[0]->payment?->due );
		self::assertSame( RiderActionResult::AmountTooHigh, $this->service->delivered( $this->rider( $this->kofi ), $shipment->id, '250', '200.00' ) );
	}

	public function test_an_order_in_two_deliveries_is_not_collected_twice(): void {
		$first  = $this->delivery( 1, $this->kofi );
		$second = $this->delivery( 1, $this->esi, group: 'g2' );
		self::assertTrue( $this->service->stops( $this->rider( $this->esi ) )[0]->parts );
		$this->service->delivered( $this->rider( $this->kofi ), $first->id, '200', '250.00' );

		self::assertSame( 50.0, $this->service->stops( $this->rider( $this->esi ) )[0]->payment?->due );
		self::assertSame( RiderActionResult::AmountChanged, $this->service->delivered( $this->rider( $this->esi ), $second->id, '250', '250.00' ) );
		self::assertSame( RiderActionResult::Delivered, $this->service->delivered( $this->rider( $this->esi ), $second->id, '50', '50.00' ) );
		self::assertSame( [ [ 'GHS' => 200.0 ], [ 'GHS' => 50.0 ] ], [ $this->service->cash_held( $this->rider( $this->kofi ) ), $this->service->cash_held( $this->rider( $this->esi ) ) ] );
	}

	public function test_a_delivery_fee_agreed_after_the_order_is_collected_with_the_goods(): void {
		$shipment = $this->delivery( 1, $this->kofi, order: [ 'meta' => $this->agreed_fee( 900 ) ] );
		$GLOBALS['cetech_de_test_wc_orders'][900] = new WC_Order( [ 'id' => 900, 'status' => 'on-hold', 'payment_method' => 'cod', 'total' => '45.00' ] );
		$kofi = $this->rider( $this->kofi );

		self::assertSame( 295.0, $this->service->stops( $kofi )[0]->payment?->due );

		$this->service->delivered( $kofi, $shipment->id, '295', '295.00' );

		$record = $this->riders->delivery( $shipment->id );
		self::assertSame( [ '295.00', '295.00' ], [ $record?->cash_due, $record?->cash_collected ] );
	}

	public function test_only_the_agreed_fee_is_due_when_the_goods_are_paid_and_nothing_once_the_fee_is_paid(): void {
		$this->delivery( 1, $this->kofi, order: [ 'date_paid' => '2026-12-24 10:00:00', 'meta' => $this->agreed_fee( 900 ) ] );
		$GLOBALS['cetech_de_test_wc_orders'][900] = new WC_Order( [ 'id' => 900, 'status' => 'on-hold', 'payment_method' => 'cod', 'total' => '45.00' ] );
		self::assertSame( 45.0, $this->service->stops( $this->rider( $this->kofi ) )[0]->payment?->due );

		$GLOBALS['cetech_de_test_wc_orders'][900] = new WC_Order( [ 'id' => 900, 'status' => 'completed', 'payment_method' => 'cod', 'total' => '45.00', 'date_paid' => '2026-12-25 08:00:00' ] );
		self::assertSame( RiderPayment::PAID, $this->service->stops( $this->rider( $this->kofi ) )[0]->payment?->state );
	}

	/** @return array<string, string> */
	private function agreed_fee( int $fee_order_id ): array {
		$agreed = FeeArrangement::start( 1 )->offer( '45', '', 100, 2, 'user:1' )->accept( 1, 3, FeeArrangement::BY_CUSTOMER )->with_fee_order( $fee_order_id )->settle( 4, FeeArrangement::BY_CUSTOMER );

		return [ FeeArrangementStore::META => (string) wp_json_encode( $agreed->to_array() ) ];
	}

	public function test_when_the_status_cannot_be_saved_the_cash_record_is_taken_back(): void {
		$shipment = $this->delivery( 1, $this->kofi );
		$broken   = $this->createMock( ShipmentRepositoryInterface::class );
		$broken->method( 'findById' )->willReturn( $shipment );
		$broken->method( 'updateFieldsWithEvent' )->willThrowException( new \RuntimeException( 'database gone' ) );
		$service  = new RiderDeliveryService(
			$this->riders,
			$this->shipments,
			$this->workspace,
			new ShipmentStatusService( $broken, new ShipmentOperationsIssueStore() ),
			$this->evidence,
			fn (): \DateTimeImmutable => $this->now
		);

		try {
			$service->delivered( $this->rider( $this->kofi ), $shipment->id, '250', '250.00' );
			self::fail( 'The page has to hear about it.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'database gone', $error->getMessage() );
		}
		self::assertNull( $this->riders->delivery( $shipment->id )?->cash_collected );
		self::assertSame( ShipmentStatus::OutForDelivery, $this->saved_status( $shipment ) );
	}

	public function test_a_failed_visit_needs_a_known_reason_and_reaches_the_shop(): void {
		$shipment = $this->delivery( 1, $this->kofi );
		$kofi     = $this->rider( $this->kofi );

		foreach ( [ [ '', '' ], [ 'made_up', 'x' ], [ 'other', '  ' ] ] as [ $reason, $note ] ) {
			self::assertSame( RiderActionResult::ReasonMissing, $this->service->failed( $kofi, $shipment->id, $reason, $note ) );
		}
		self::assertSame( RiderActionResult::Failed, $this->service->failed( $kofi, $shipment->id, 'no_answer', str_repeat( 'é', 400 ) ) );
		self::assertSame( ShipmentStatus::FailedAttempt, $this->saved_status( $shipment ) );
		$events = $this->shipments->findEvents( $shipment->id );
		$note   = implode( '|', array_map( static fn ( object $event ): string => (string) $event->internal_note, $events ) );
		self::assertStringContainsString( 'Rider Kofi: Customer did not answer. ' . str_repeat( 'é', 300 ), $note );
		self::assertStringNotContainsString( str_repeat( 'é', 301 ), $note );
		self::assertSame( RiderActionResult::Started, $this->service->start( $kofi, $shipment->id ), 'They can try again.' );
	}

	public function test_nothing_can_be_done_with_a_waiting_or_cancelled_delivery(): void {
		$waiting   = $this->delivery( 1, $this->kofi, ShipmentStatus::AwaitingFulfilment );
		$cancelled = $this->delivery( 2, $this->kofi, order: [ 'status' => 'cancelled' ] );
		$kofi      = $this->rider( $this->kofi );

		foreach ( [ $waiting, $cancelled ] as $shipment ) {
			self::assertSame( RiderActionResult::NotPossible, $this->service->start( $kofi, $shipment->id ) );
			self::assertSame( RiderActionResult::NotPossible, $this->service->delivered( $kofi, $shipment->id, '250', '250.00' ) );
			self::assertSame( RiderActionResult::NotPossible, $this->service->failed( $kofi, $shipment->id, 'refused', '' ) );
		}
	}
}
