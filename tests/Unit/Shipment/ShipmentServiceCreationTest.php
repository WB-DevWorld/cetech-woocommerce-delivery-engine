<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentStore;
use CetechDeliveryEngine\Application\Shipment\HistoricalOrderShipmentContextFactory;
use CetechDeliveryEngine\Application\Shipment\HistoricalShipmentPlanner;
use CetechDeliveryEngine\Application\Shipment\PaidOrderShipmentSubscriber;
use CetechDeliveryEngine\Application\Shipment\ShipmentCreationFailureStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentService;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentCreationErrorCode;
use CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Unit\Configuration\Admin\InMemoryAuditLogRepository;
use PHPUnit\Framework\TestCase;

final class ShipmentServiceCreationTest extends TestCase {

	private FeatureFlags $flags;

	private ShipmentRepositoryInterface $shipments;

	private ShipmentCreationFailureStore $failures;

	private CodAwaitingShipmentStore $cod;

	private InMemoryAuditLogRepository $audit;

	private ShipmentService $service;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options']   = [];
		$GLOBALS['cetech_de_test_wc_orders'] = [];

		$this->flags     = new FeatureFlags();
		$this->shipments = ShipmentCreationFixtures::repository();
		$this->failures  = new ShipmentCreationFailureStore();
		$this->cod       = new CodAwaitingShipmentStore();
		$this->audit     = new InMemoryAuditLogRepository();
		$factory         = new HistoricalOrderShipmentContextFactory( new OrderDeliverySnapshotReader() );
		$planner         = new HistoricalShipmentPlanner();
		$evaluator       = new CodAwaitingShipmentEvaluator(
			$this->flags,
			$factory,
			$planner,
			$this->shipments,
			$this->cod
		);
		$this->service   = new ShipmentService(
			$this->flags,
			$factory,
			$planner,
			$this->shipments,
			$this->failures,
			$this->audit,
			new Logger(),
			$evaluator
		);
	}

	public function test_feature_flag_off_is_a_noop(): void {
		$order = $this->paid_delivery_order( 2001 );

		$result = $this->service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::FeatureDisabled, $result->outcome );
		self::assertSame( [], $this->shipments->findByOrderId( 2001 ) );
		self::assertFalse( $this->failures->is_failed( $order ) );
		self::assertSame( [], $this->failures->failed_order_ids() );
	}

	public function test_unpaid_order_is_a_noop(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = $this->paid_delivery_order( 2002, paid: false, status: 'pending' );

		$result = $this->service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::NotPaid, $result->outcome );
		self::assertSame( [], $this->shipments->findByOrderId( 2002 ) );
	}

	public function test_non_delivery_engine_order_is_a_noop(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = ShipmentCreationFixtures::paid_order( 2003, [], [], null, true, 'processing' );

		$result = $this->service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::NotDeliveryEngineOrder, $result->outcome );
		self::assertSame( [], $this->shipments->findByOrderId( 2003 ) );
		self::assertFalse( $this->failures->is_failed( $order ) );
	}

	public function test_pickup_only_paid_order_is_success_with_zero_shipments(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$pickup = 'in_store|store_pickup|pickup';
		$line   = ShipmentCreationFixtures::line( $pickup, 21, 602, 'Store Pickup', null, '0.00' );
		$order  = ShipmentCreationFixtures::paid_order(
			2004,
			[ ShipmentCreationFixtures::product_item_from_line( $line ) ],
			[],
			ShipmentCreationFixtures::package( [ ShipmentCreationFixtures::group( $pickup, '0.00', 1, true ) ], 'GBP', 4, '0.00' )
		);

		$result = $this->service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::ZeroShipmentsPickupOnly, $result->outcome );
		self::assertTrue( $result->is_success() );
		self::assertSame( [], $this->shipments->findByOrderId( 2004 ) );
		self::assertFalse( $this->failures->is_failed( $order ) );
		self::assertSame( 'succeeded', $order->get_meta( ShipmentCreationFailureStore::STATE_META, true ) );
	}

	public function test_paid_delivery_order_creates_shipment_items_and_initial_event(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order  = $this->paid_delivery_order( 2005 );
		$result = $this->service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::Created, $result->outcome );
		self::assertCount( 1, $result->shipments );
		$shipment = $result->shipments[0];
		self::assertSame( ShipmentStatus::AwaitingFulfilment, $shipment->status );
		self::assertSame( 'awaiting_fulfilment', $shipment->status->value );
		self::assertNotSame( 'Awaiting fulfilment', $shipment->status->value );
		self::assertSame( 'international|delivery|12', $shipment->delivery_group_id );
		self::assertSame( 'International Air', $shipment->delivery_offer_public_label );
		self::assertSame( '5-7 business days', $shipment->eta_original );
		self::assertSame( '5-7 business days', $shipment->eta_current );
		self::assertSame( '25.0000', $shipment->customer_paid_shipping_amount );
		self::assertNull( $shipment->supplier_id );
		self::assertNull( $shipment->origin_id );
		self::assertNull( $shipment->logistics_profile_id );
		self::assertNull( $shipment->route );
		self::assertNull( $shipment->service_level );
		self::assertNull( $shipment->public_carrier_name );

		$items = $this->shipments->findItems( $shipment->id );
		self::assertCount( 1, $items );
		self::assertSame( 501, $items[0]->order_item_id );

		$events = $this->shipments->findEvents( $shipment->id );
		self::assertCount( 1, $events );
		self::assertSame( ShipmentEventType::Created, $events[0]->event_type->knownType() );
		self::assertSame( 'created', $events[0]->event_type->value );
		self::assertSame( ShipmentStatus::AwaitingFulfilment, $events[0]->to_status );
	}

	public function test_second_identical_invocation_creates_none(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = $this->paid_delivery_order( 2006 );
		$first = $this->service->create_for_paid_order( $order );
		$again = $this->service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::Created, $first->outcome );
		self::assertSame( ShipmentCreationOutcome::AlreadyExistsComplete, $again->outcome );
		self::assertCount( 1, $this->shipments->findByOrderId( 2006 ) );
		self::assertCount( 1, $this->shipments->findEvents( $first->shipments[0]->id ) );
		self::assertCount( 1, $this->shipments->findItems( $first->shipments[0]->id ) );
	}

	public function test_cancelled_order_does_not_newly_create(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = $this->paid_delivery_order( 2007, paid: true, status: 'cancelled' );

		$result = $this->service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::Ineligible, $result->outcome );
		self::assertSame( [], $this->shipments->findByOrderId( 2007 ) );
	}

	public function test_malformed_snapshot_records_persistent_failure(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = ShipmentCreationFixtures::paid_order(
			2008,
			[],
			[],
			null,
			true,
			'processing'
		);
		$order->update_meta_data( \CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT, '{not-json' );
		$order->update_meta_data( \CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION, '1' );
		$order->save();

		$result = $this->service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::InvalidSnapshot, $result->outcome );
		self::assertSame( ShipmentCreationErrorCode::MalformedGroupSnapshot, $result->error_code );
		self::assertTrue( $this->failures->is_failed( $order ) );
		self::assertSame( [ 2008 ], $this->failures->failed_order_ids() );
		self::assertSame( 'shipment_creation_failed', $this->audit->entries[0]['action'] ?? null );
	}

	public function test_payment_and_status_hooks_are_idempotent(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order      = $this->paid_delivery_order( 2009 );
		$subscriber = new PaidOrderShipmentSubscriber( $this->service );

		$subscriber->handle_payment_complete( 2009 );
		$subscriber->handle_payment_complete( 2009 );
		$subscriber->handle_paid_status( 2009, $order );

		self::assertCount( 1, $this->shipments->findByOrderId( 2009 ) );
		$shipment = $this->shipments->findByOrderId( 2009 )[0];
		self::assertCount( 1, $this->shipments->findEvents( $shipment->id ) );
	}

	public function test_processing_and_completed_fallbacks_require_paid(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$unpaid      = $this->paid_delivery_order( 2010, paid: false, status: 'processing' );
		$subscriber  = new PaidOrderShipmentSubscriber( $this->service );
		$subscriber->handle_paid_status( 2010, $unpaid );
		self::assertSame( [], $this->shipments->findByOrderId( 2010 ) );

		$paid = $this->paid_delivery_order( 2011, paid: true, status: 'processing' );
		$subscriber->handle_paid_status( 2011, $paid );
		self::assertCount( 1, $this->shipments->findByOrderId( 2011 ) );
	}

	public function test_order_completed_before_a_shipment_exists_does_not_start_one(): void {
		$this->flags->set( 'enable_shipment_records', true );

		foreach ( [ 2020 => 'bacs', 2021 => 'cod' ] as $order_id => $method ) {
			$order = $this->paid_delivery_order( $order_id, status: 'completed', payment_method: $method );

			( new PaidOrderShipmentSubscriber( $this->service ) )->handle_paid_status( $order_id, $order );
			$result = $this->service->create_for_paid_order( $order );

			self::assertSame( ShipmentCreationOutcome::OrderAlreadyCompleted, $result->outcome );
			self::assertTrue( $result->is_success() );
			self::assertSame( [], $this->shipments->findByOrderId( $order_id ) );
			self::assertFalse( $this->failures->is_failed( $order ) );
			self::assertFalse( $this->cod->is_awaiting( $order ) );
		}
	}

	public function test_payment_that_completes_the_order_itself_still_creates_the_shipment(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order      = $this->paid_delivery_order( 2022, status: 'completed' );
		$subscriber = new PaidOrderShipmentSubscriber( $this->service );

		// WooCommerce fires the status hook before woocommerce_payment_complete.
		$subscriber->handle_paid_status( 2022, $order );
		$subscriber->handle_payment_complete( 2022 );

		self::assertCount( 1, $this->shipments->findByOrderId( 2022 ) );
		self::assertSame( ShipmentStatus::AwaitingFulfilment, $this->shipments->findByOrderId( 2022 )[0]->status );
	}

	public function test_staff_retry_and_staff_creation_still_work_on_a_completed_order(): void {
		$this->flags->set( 'enable_shipment_records', true );

		$retried = $this->service->create_for_paid_order( $this->paid_delivery_order( 2023, status: 'completed' ), ShipmentEventSource::Retry );
		$manual  = $this->service->create_from_historical_order_for_staff( $this->paid_delivery_order( 2024, status: 'completed' ), 7 );

		self::assertSame( ShipmentCreationOutcome::Created, $retried->outcome );
		self::assertSame( ShipmentCreationOutcome::Created, $manual->outcome );
	}

	public function test_completing_an_order_leaves_its_existing_shipment_alone(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = $this->paid_delivery_order( 2025 );
		$first = $this->service->create_for_paid_order( $order )->shipments[0];
		$order->set_status( 'completed' );

		$result = $this->service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::AlreadyExistsComplete, $result->outcome );
		self::assertSame( $first->id, $result->shipments[0]->id );
		self::assertCount( 1, $this->shipments->findEvents( $first->id ) );
	}

	public function test_payment_complete_event_creates_once(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order      = $this->paid_delivery_order( 2012 );
		$subscriber = new PaidOrderShipmentSubscriber( $this->service );

		$subscriber->handle_payment_complete( 2012 );

		self::assertCount( 1, $this->shipments->findByOrderId( 2012 ) );
		self::assertSame( 'bacs', $order->get_payment_method() );
		self::assertNotNull( $order->get_date_paid() );
	}

	public function test_payment_complete_repeated_does_not_duplicate(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$this->paid_delivery_order( 2013 );
		$subscriber = new PaidOrderShipmentSubscriber( $this->service );

		$subscriber->handle_payment_complete( 2013 );
		$subscriber->handle_payment_complete( 2013 );

		self::assertCount( 1, $this->shipments->findByOrderId( 2013 ) );
		self::assertCount( 1, $this->shipments->findEvents( $this->shipments->findByOrderId( 2013 )[0]->id ) );
	}

	public function test_processing_fallback_with_paid_date_creates(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order      = $this->paid_delivery_order( 2014, paid: true, status: 'processing' );
		$subscriber = new PaidOrderShipmentSubscriber( $this->service );

		$subscriber->handle_paid_status( 2014, $order );

		self::assertCount( 1, $this->shipments->findByOrderId( 2014 ) );
	}

	public function test_cod_processing_without_paid_date_does_not_create(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = $this->paid_delivery_order(
			2015,
			paid: true,
			status: 'processing',
			date_paid: null,
			payment_method: 'cod'
		);
		$subscriber = new PaidOrderShipmentSubscriber( $this->service );

		self::assertTrue( $order->is_paid() );
		self::assertNull( $order->get_date_paid() );

		$subscriber->handle_paid_status( 2015, $order );
		$direct = $this->service->create_for_paid_order( $order );

		self::assertSame( [], $this->shipments->findByOrderId( 2015 ) );
		self::assertSame( ShipmentCreationOutcome::NotPaid, $direct->outcome );
		self::assertTrue( $this->cod->is_awaiting( $order ) );
		self::assertSame( [ 2015 ], $this->cod->awaiting_order_ids() );
	}

	public function test_cod_completed_without_paid_date_does_not_create(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = $this->paid_delivery_order(
			2016,
			paid: true,
			status: 'completed',
			date_paid: null,
			payment_method: 'cod'
		);
		$subscriber = new PaidOrderShipmentSubscriber( $this->service );

		$subscriber->handle_paid_status( 2016, $order );

		self::assertSame( [], $this->shipments->findByOrderId( 2016 ) );
	}

	public function test_processing_status_alone_does_not_prove_payment(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = $this->paid_delivery_order(
			2017,
			paid: true,
			status: 'processing',
			date_paid: null,
			payment_method: 'bacs'
		);

		$result = $this->service->create_for_paid_order( $order );

		self::assertTrue( $order->is_paid() );
		self::assertSame( 'processing', $order->get_status() );
		self::assertSame( ShipmentCreationOutcome::NotPaid, $result->outcome );
		self::assertSame( [], $this->shipments->findByOrderId( 2017 ) );
	}

	public function test_payment_complete_event_creates_even_without_paid_date(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = $this->paid_delivery_order(
			2018,
			paid: true,
			status: 'processing',
			date_paid: null,
			payment_method: 'cod'
		);
		$subscriber = new PaidOrderShipmentSubscriber( $this->service );

		$subscriber->handle_payment_complete( 2018 );

		self::assertNull( $order->get_date_paid() );
		self::assertCount( 1, $this->shipments->findByOrderId( 2018 ) );
	}

	public function test_genuine_paid_non_cod_order_creates_normally(): void {
		$this->flags->set( 'enable_shipment_records', true );
		$order = $this->paid_delivery_order(
			2019,
			paid: true,
			status: 'processing',
			date_paid: '2026-08-19 09:00:00',
			payment_method: 'bacs'
		);

		$result = $this->service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::Created, $result->outcome );
		self::assertCount( 1, $this->shipments->findByOrderId( 2019 ) );
		self::assertSame( 'bacs', $order->get_payment_method() );
	}

	private function paid_delivery_order(
		int $order_id,
		bool $paid = true,
		string $status = 'processing',
		mixed $date_paid = false,
		string $payment_method = 'bacs'
	): \WC_Order {
		$group_id = 'international|delivery|12';
		$line     = ShipmentCreationFixtures::line( $group_id );

		return ShipmentCreationFixtures::paid_order(
			$order_id,
			[ ShipmentCreationFixtures::product_item_from_line( $line ) ],
			[ ShipmentCreationFixtures::wc_shipping_line( $group_id ) ],
			ShipmentCreationFixtures::package( [ ShipmentCreationFixtures::group( $group_id ) ] ),
			$paid,
			$status,
			$date_paid,
			$payment_method
		);
	}

	public function test_paid_pickup_starts_as_awaiting_and_never_as_ready(): void {
		$service = $this->service_that_records_pickups();
		$order   = $this->paid_pickup_order( 2901, 'processing' );

		$result = $service->create_for_paid_order( $order );

		self::assertSame( ShipmentCreationOutcome::Created, $result->outcome );
		self::assertCount( 1, $result->shipments );
		self::assertSame( ShipmentStatus::AwaitingFulfilment, $result->shipments[0]->status );
		self::assertSame( 'store_pickup', $result->shipments[0]->fulfilment_choice );
		self::assertSame( '2901-P1', $result->shipments[0]->shipment_number );
		self::assertSame( ShipmentCreationOutcome::AlreadyExistsComplete, $service->create_for_paid_order( $order )->outcome );
	}

	public function test_finished_order_does_not_start_a_pickup_record(): void {
		$result = $this->service_that_records_pickups()->create_for_paid_order( $this->paid_pickup_order( 2902, 'completed' ) );

		self::assertSame( ShipmentCreationOutcome::ZeroShipmentsPickupOnly, $result->outcome );
		self::assertSame( [], $this->shipments->findByOrderId( 2902 ) );
	}

	private function service_that_records_pickups(): ShipmentService {
		$this->flags->set( 'enable_shipment_records', true );
		$this->flags->set( 'enable_pickup_collection', true );

		return new ShipmentService(
			$this->flags,
			new HistoricalOrderShipmentContextFactory( new OrderDeliverySnapshotReader(), $this->flags ),
			new HistoricalShipmentPlanner(),
			$this->shipments,
			$this->failures,
			$this->audit,
			new Logger()
		);
	}

	private function paid_pickup_order( int $order_id, string $status ): \WC_Order {
		$group = 'in_store|store_pickup|pickup';
		$line  = ShipmentCreationFixtures::line( $group, 21, 602, 'Store Pickup', null, '0.00', offer_id: null, pickup_location: 'Main showroom' );

		return ShipmentCreationFixtures::paid_order(
			$order_id,
			[ ShipmentCreationFixtures::product_item_from_line( $line ) ],
			[],
			ShipmentCreationFixtures::package( [ ShipmentCreationFixtures::group( $group, '0.00', 1, true ) ], 'GBP', 4, '0.00' ),
			true,
			$status
		);
	}
}
