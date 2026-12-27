<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Rider;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Rider\RiderDeliveryService;
use CetechDeliveryEngine\Application\Rider\RiderLinks;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentStore;
use CetechDeliveryEngine\Application\Shipment\HistoricalOrderShipmentContextFactory;
use CetechDeliveryEngine\Application\Shipment\HistoricalShipmentPlanner;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Rider\Rider;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use CetechDeliveryEngine\Tests\Support\Rider\InMemoryRiderStore;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;
use PHPUnit\Framework\TestCase;
use WC_Order;

/** One shop with two riders, Kofi and Esi. */
abstract class RiderTestCase extends TestCase {

	protected InMemoryRiderStore $riders;

	protected WpdbShipmentRepository $shipments;

	protected ShipmentWorkspaceQuery $workspace;

	protected CodAwaitingShipmentEvaluator $evidence;

	protected RiderDeliveryService $service;

	protected RiderLinks $links;

	protected \DateTimeImmutable $now;

	protected string $secret = 'a-site-secret-that-is-long-enough';

	protected int $kofi;

	protected int $esi;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/Support/Rider/wordpress-page-stubs.php';
		$GLOBALS['cetech_de_test_options']                = [];
		$GLOBALS['cetech_de_test_wc_orders']              = [];
		$GLOBALS['cetech_de_test_wc_get_orders_omit_ids'] = [];
		$GLOBALS['cetech_de_test_wc']                     = (object) [
			'countries' => new class() {
				public function get_country_calling_code( string $country ): string {
					return 'GH' === $country ? '+233' : '';
				}

				public function get_base_country(): string {
					return 'GH';
				}
			},
		];

		$this->now       = new \DateTimeImmutable( '2026-12-25 09:00:00', new \DateTimeZone( 'UTC' ) );
		$this->riders    = new InMemoryRiderStore();
		$this->shipments = ShipmentCreationFixtures::repository();
		$this->workspace = new ShipmentWorkspaceQuery( $this->shipments );
		$this->evidence  = new CodAwaitingShipmentEvaluator( new FeatureFlags(), new HistoricalOrderShipmentContextFactory( new OrderDeliverySnapshotReader() ), new HistoricalShipmentPlanner(), $this->shipments, new CodAwaitingShipmentStore() );
		$this->service   = new RiderDeliveryService(
			$this->riders,
			$this->shipments,
			$this->workspace,
			new ShipmentStatusService( $this->shipments, new ShipmentOperationsIssueStore() ),
			$this->evidence,
			fn (): \DateTimeImmutable => $this->now
		);
		$this->links     = new RiderLinks( $this->riders, fn (): \DateTimeImmutable => $this->now, fn (): string => $this->secret );
		$this->kofi      = $this->riders->add( 'Kofi', '024 000 0001' );
		$this->esi       = $this->riders->add( 'Esi', '024 000 0002' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_wc'], $GLOBALS['cetech_de_test_is_admin'], $GLOBALS['cetech_de_test_logged_in'] );
		$_POST = [];
		$_GET  = [];
		parent::tearDown();
	}

	/** @param array<string, mixed> $order */
	protected function delivery( int $order_id, ?int $rider_id, ShipmentStatus $status = ShipmentStatus::OutForDelivery, array $order = [], string $group = 'g1', ?string $delivered_at = null, string $choice = 'delivery', ?int $option = null ): Shipment {
		$shipment = $this->shipments->ensureCompleteAggregate(
			Shipment::create( $order_id, $group, $status, 'in_warehouse', $choice, delivery_offer_id: $option, currency_code: 'GHS', delivered_at: $delivered_at ),
			[ ShipmentItem::create( 0, $order_id, 500 + $order_id, 2, 10, null, 'Widget' ) ]
		)->shipment;
		$GLOBALS['cetech_de_test_wc_orders'][ $order_id ] ??= new WC_Order(
			$order + [
				'id'                => $order_id,
				'status'            => 'processing',
				'payment_method'    => 'cod',
				'currency'          => 'GHS',
				'total'             => '250.00',
				'billing_full_name' => 'Ama Test',
				'shipping_address'  => "Ama Test<br/>{$order_id} Example Road<br/>Osu",
				'shipping_country'  => 'GH',
				'billing_country'   => 'GH',
				'billing_phone'     => '024 412 3456',
				'customer_note'     => 'Blue gate',
			]
		);
		if ( null !== $rider_id ) {
			$this->riders->assign( $shipment->id, $rider_id, 9 );
		}

		return $shipment;
	}

	protected function rider( int $id ): Rider {
		$rider = $this->riders->rider( $id );
		self::assertNotNull( $rider );

		return $rider;
	}

	protected function saved_status( Shipment $shipment ): ShipmentStatus {
		$saved = $this->shipments->findById( $shipment->id );
		self::assertNotNull( $saved );

		return $saved->status;
	}
}
