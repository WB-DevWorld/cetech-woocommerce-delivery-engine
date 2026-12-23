<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Application\Shipment\CollectionHold;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusChangeRequest;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use CetechDeliveryEngine\Presentation\Admin\ShipmentPresentation;
use PHPUnit\Framework\TestCase;

final class CollectionHoldTest extends TestCase {

	private mixed $saved_options;

	private WpdbShipmentRepository $repository;

	private ShipmentOperationsIssueStore $issues;

	private ShipmentOperationsIssueQuery $query;

	protected function setUp(): void {
		parent::setUp();

		$this->saved_options               = $GLOBALS['cetech_de_test_options'] ?? null;
		$GLOBALS['cetech_de_test_options'] = [];
		$flags                             = new FeatureFlags();
		$flags->set( 'enable_shipment_records', true );

		$this->repository = ShipmentCreationFixtures::repository();
		$this->issues     = new ShipmentOperationsIssueStore();
		$this->query      = new ShipmentOperationsIssueQuery( $flags, $this->repository, $this->issues );
	}

	protected function tearDown(): void {
		$GLOBALS['cetech_de_test_options'] = $this->saved_options;

		parent::tearDown();
	}

	public function test_the_customer_has_the_whole_last_day(): void {
		// Ready on 22 December, so 29 December is the last day and the 30th is too late.
		self::assertSame( '2026-12-22 00:00:00', CollectionHold::overdue_before( new \DateTimeImmutable( '2026-12-29 23:59:00 UTC' ) ) );
		self::assertSame( '2026-12-23 00:00:00', CollectionHold::overdue_before( new \DateTimeImmutable( '2026-12-30 00:00:00 UTC' ) ) );
	}

	public function test_only_pickups_past_their_last_day_need_attention(): void {
		$overdue = $this->pickup( 8001, 9 );
		$this->pickup( 8002, 6 );

		self::assertSame( [ $overdue->id ], array_column( $this->query->list(), 'shipment_id' ) );
		self::assertSame( [ ShipmentOperationsIssueQuery::CODE_COLLECTION_OVERDUE ], $this->query->list()[0]['codes'] );
		self::assertStringContainsString( '7 days', $this->query->list()[0]['reasons'][0] );
		self::assertSame( 1, $this->query->total() );

		$service = new ShipmentStatusService( $this->repository, $this->issues );
		self::assertTrue( $service->change( $overdue->id, ShipmentStatus::Collected, ShipmentStatusChangeRequest::staff_normal( '', 9 ) )->ok );
		self::assertSame( 0, $this->query->total() );
	}

	public function test_getting_ready_again_starts_the_days_again(): void {
		$shipment = $this->pickup( 8003, 20 );
		$this->ready( $shipment->id, 2 );

		self::assertSame( 0, $this->query->total() );
	}

	public function test_staff_can_keep_a_pickup_longer(): void {
		$shipment = $this->pickup( 8006, 9 );
		$service  = new ShipmentStatusService( $this->repository, $this->issues );
		self::assertSame( 1, $this->query->total() );

		self::assertTrue( $service->keep_for_collection( $shipment->id, 'Travelling', 9 )->ok );

		$events = $this->repository->findEvents( $shipment->id );
		$last   = $events[ count( $events ) - 1 ];
		self::assertSame( 0, $this->query->total() );
		self::assertSame( 'Travelling', $last->internal_note );
		self::assertSame( 'Kept longer for collection', ShipmentPresentation::event_label( $last ) );
		self::assertNotSame( '', CollectionHold::last_day( $events ) );
		self::assertSame( ShipmentStatus::ReadyForCollection, $this->repository->findById( $shipment->id )?->status );

		self::assertTrue( $service->change( $shipment->id, ShipmentStatus::Collected, ShipmentStatusChangeRequest::staff_normal( '', 9 ) )->ok );
		self::assertFalse( $service->keep_for_collection( $shipment->id, '', 9 )->ok );
	}

	public function test_an_overdue_pickup_with_another_issue_is_counted_once(): void {
		$overdue = $this->pickup( 8004, 9 );
		$recent  = $this->pickup( 8005, 1 );
		$this->issues->add( $overdue->id, $overdue->order_id, ShipmentOperationsIssueStore::CODE_REFUND_REQUIRES_REVIEW );
		$this->issues->add( $recent->id, $recent->order_id, ShipmentOperationsIssueStore::CODE_REFUND_REQUIRES_REVIEW );

		self::assertCount( 2, $this->query->list() );
		self::assertSame( 2, $this->query->total() );
	}

	private function pickup( int $order_id, int $days_ago ): Shipment {
		$shipment = $this->repository->create(
			Shipment::create( $order_id, 'in_store|store_pickup|p3', status: ShipmentStatus::ReadyForCollection, fulfilment_choice: 'store_pickup', shipment_number: $order_id . '-P1' )
		);
		$this->ready( $shipment->id, $days_ago );

		return $shipment;
	}

	private function ready( int $shipment_id, int $days_ago ): void {
		$this->repository->appendEvent(
			ShipmentEvent::create(
				$shipment_id,
				ShipmentEventType::StatusChanged,
				ShipmentEventSource::Staff,
				ShipmentStatus::Processing,
				ShipmentStatus::ReadyForCollection,
				event_at: gmdate( 'Y-m-d H:i:s', time() - $days_ago * 86400 )
			)
		);
	}
}
