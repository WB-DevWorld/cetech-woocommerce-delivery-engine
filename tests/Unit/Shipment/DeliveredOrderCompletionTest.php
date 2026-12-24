<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentStore;
use CetechDeliveryEngine\Application\Shipment\DeliveredOrderCompletionSubscriber;
use CetechDeliveryEngine\Application\Shipment\HistoricalOrderShipmentContextFactory;
use CetechDeliveryEngine\Application\Shipment\HistoricalShipmentPlanner;
use CetechDeliveryEngine\Application\Shipment\ShipmentRefundInspector;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use PHPUnit\Framework\TestCase;

final class DeliveredOrderCompletionTest extends TestCase {

	private WpdbShipmentRepository $shipments;

	private FeatureFlags $flags;

	private DeliveredOrderCompletionSubscriber $subscriber;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options']   = [];
		$GLOBALS['cetech_de_test_wc_orders'] = [];

		$this->flags = new FeatureFlags();
		$this->flags->set( 'enable_shipment_records', true );
		$this->flags->set( DeliveredOrderCompletionSubscriber::FLAG, true );
		$this->shipments  = ShipmentCreationFixtures::repository();
		$this->subscriber = new DeliveredOrderCompletionSubscriber(
			$this->flags,
			$this->shipments,
			new CodAwaitingShipmentEvaluator(
				$this->flags,
				new HistoricalOrderShipmentContextFactory( new OrderDeliverySnapshotReader() ),
				new HistoricalShipmentPlanner(),
				$this->shipments,
				new CodAwaitingShipmentStore()
			),
			new ShipmentRefundInspector()
		);
	}

	public function test_the_switch_is_off_by_default(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ DeliveredOrderCompletionSubscriber::FLAG ] );
	}

	public function test_nothing_happens_while_the_switch_or_shipment_records_are_off(): void {
		foreach ( [ DeliveredOrderCompletionSubscriber::FLAG, 'enable_shipment_records' ] as $i => $flag ) {
			$this->flags->set( $flag, false );
			$order = $this->order( 6100 + $i, [ 1 => 1 ] );
			$this->arrive( $this->shipment( $order, 'a', ShipmentStatus::Delivered, [ 1 => 1 ] ) );
			self::assertSame( 'processing', $order->get_status() );
			$this->flags->set( $flag, true );
		}
	}

	public function test_the_last_delivery_completes_the_order_and_an_earlier_one_does_not(): void {
		$order = $this->order( 6110, [ 1 => 1, 2 => 3 ] );
		$first = $this->shipment( $order, 'a', ShipmentStatus::Delivered, [ 1 => 1 ] );
		$last  = $this->shipment( $order, 'b', ShipmentStatus::InTransit, [ 2 => 3 ] );

		$this->arrive( $first );
		self::assertSame( 'processing', $order->get_status() );

		$this->shipments->update( $last->withStatus( ShipmentStatus::Delivered ) );
		$this->arrive( $last );
		self::assertSame( 'completed', $order->get_status() );
		self::assertCount( 1, $order->notes );
	}

	public function test_a_collected_pickup_counts(): void {
		$order = $this->order( 6120, [ 1 => 1 ] );
		$this->arrive( $this->shipment( $order, 'p', ShipmentStatus::Collected, [ 1 => 1 ], 'store_pickup' ), 'collected' );

		self::assertSame( 'completed', $order->get_status() );
	}

	public function test_part_delivery_part_pickup_waits_for_both(): void {
		$order    = $this->order( 6121, [ 1 => 1, 2 => 1 ] );
		$delivery = $this->shipment( $order, 'a', ShipmentStatus::Delivered, [ 1 => 1 ] );
		$pickup   = $this->shipment( $order, 'p', ShipmentStatus::ReadyForCollection, [ 2 => 1 ], 'store_pickup' );

		$this->arrive( $delivery );
		self::assertSame( 'processing', $order->get_status() );

		$this->shipments->update( $pickup->withStatus( ShipmentStatus::Collected ) );
		$this->arrive( $pickup, 'collected' );
		self::assertSame( 'completed', $order->get_status() );
	}

	public function test_a_pickup_without_a_record_keeps_a_mixed_order_open(): void {
		$order = $this->order( 6122, [ 1 => 1, 2 => 1 ] );
		$this->arrive( $this->shipment( $order, 'a', ShipmentStatus::Delivered, [ 1 => 1 ] ) );

		self::assertSame( 'processing', $order->get_status() );
	}

	public function test_a_repeated_hook_does_not_complete_twice_or_add_a_shipment(): void {
		$order    = $this->order( 6123, [ 1 => 1 ] );
		$shipment = $this->shipment( $order, 'a', ShipmentStatus::Delivered, [ 1 => 1 ] );

		$this->arrive( $shipment );
		$this->arrive( $shipment );

		self::assertSame( 'completed', $order->get_status() );
		self::assertCount( 1, $order->notes );
		self::assertCount( 1, $this->shipments->findByOrderId( 6123 ) );
	}

	public function test_an_order_without_confirmed_payment_stays_open(): void {
		$cases = [
			6130 => [ 'cod', null ],
			6131 => [ 'bacs', null ],
		];

		foreach ( $cases as $id => [ $method, $paid ] ) {
			$order = $this->order( $id, [ 1 => 1 ], 'processing', $method, $paid );
			$this->arrive( $this->shipment( $order, 'a', ShipmentStatus::Delivered, [ 1 => 1 ] ) );
			self::assertSame( 'processing', $order->get_status() );
		}
	}

	public function test_only_a_processing_order_is_completed(): void {
		foreach ( [ 'pending', 'on-hold', 'cancelled', 'refunded', 'failed', 'completed' ] as $i => $status ) {
			$order = $this->order( 6140 + $i, [ 1 => 1 ], $status );
			$this->arrive( $this->shipment( $order, 'a', ShipmentStatus::Delivered, [ 1 => 1 ] ) );
			self::assertSame( $status, $order->get_status() );
			self::assertSame( [], $order->notes );
		}
	}

	public function test_a_line_or_piece_that_no_shipment_delivered_keeps_the_order_open(): void {
		$service = $this->order( 6150, [ 1 => 1, 2 => 1 ] );
		$this->arrive( $this->shipment( $service, 'a', ShipmentStatus::Delivered, [ 1 => 1 ] ) );
		self::assertSame( 'processing', $service->get_status() );

		$short = $this->order( 6151, [ 1 => 3 ] );
		$this->arrive( $this->shipment( $short, 'a', ShipmentStatus::Delivered, [ 1 => 2 ] ) );
		self::assertSame( 'processing', $short->get_status() );
	}

	public function test_a_cancelled_shipment_blocks_unless_its_pieces_were_refunded(): void {
		$order = $this->order( 6160, [ 1 => 1, 2 => 2 ] );
		$done  = $this->shipment( $order, 'a', ShipmentStatus::Delivered, [ 1 => 1 ] );
		$this->shipment( $order, 'b', ShipmentStatus::Cancelled, [ 2 => 2 ] );

		$this->arrive( $done );
		self::assertSame( 'processing', $order->get_status() );

		$order->set_refunded_qty( 2, -2 );
		$this->arrive( $done );
		self::assertSame( 'completed', $order->get_status() );
	}

	public function test_other_statuses_and_unknown_shipments_are_ignored(): void {
		$order = $this->order( 6170, [ 1 => 1 ] );
		$this->arrive( $this->shipment( $order, 'a', ShipmentStatus::Delivered, [ 1 => 1 ] ), 'dispatched' );
		$this->subscriber->handle_status_recorded( 999999, 'delivered' );
		$this->subscriber->handle_status_recorded( null, [] );

		self::assertSame( 'processing', $order->get_status() );
	}

	private function arrive( Shipment $shipment, string $status = 'delivered' ): void {
		$this->subscriber->handle_status_recorded( $shipment->id, $status );
	}

	/** @param array<int, int> $lines Quantity by order line id. */
	private function order( int $id, array $lines, string $status = 'processing', string $method = 'bacs', ?string $paid = '2026-12-24 10:00:00' ): \WC_Order {
		$order = new class( [ 'id' => $id, 'status' => $status, 'payment_method' => $method, 'date_paid' => $paid ] ) extends \WC_Order {
			/** @var list<string> */
			public array $notes = [];

			public function update_status( string $status, string $note = '' ): bool {
				$this->set_status( $status );
				$this->notes[] = $note;

				return true;
			}
		};
		foreach ( $lines as $line_id => $quantity ) {
			$order->add_product_item( $line_id, $quantity );
		}
		$order->save();

		return $order;
	}

	/** @param array<int, int> $lines Quantity by order line id. */
	private function shipment( \WC_Order $order, string $group, ShipmentStatus $status, array $lines, string $choice = 'delivery' ): Shipment {
		$items = [];
		foreach ( $lines as $line_id => $quantity ) {
			$items[] = ShipmentItem::create( 0, $order->get_id(), $line_id, $quantity );
		}

		return $this->shipments->ensureCompleteAggregate(
			Shipment::create( $order->get_id(), $group, $status, 'in_warehouse', $choice, currency_code: 'GHS' ),
			$items
		)->shipment;
	}
}
