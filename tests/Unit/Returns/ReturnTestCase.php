<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnPolicyHistory;
use CetechDeliveryEngine\Application\Returns\ReturnService;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ReturnMethod;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use CetechDeliveryEngine\Tests\Support\Returns\InMemoryReturnStore;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;
use PHPUnit\Framework\TestCase;
use WC_Order;

/** Order 7 with two lines in one shipment: two drills (line 71) and one ladder (line 72). */
abstract class ReturnTestCase extends TestCase {

	protected const DRILL  = 71;
	protected const LADDER = 72;

	protected InMemoryReturnStore $returns;

	protected WpdbShipmentRepository $shipments;

	protected ReturnService $service;

	protected ReturnPolicyHistory $policies;

	protected \DateTimeImmutable $now;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/Support/Rider/wordpress-page-stubs.php';
		$GLOBALS['cetech_de_test_options']                = [];
		$GLOBALS['cetech_de_test_actions']                = [];
		$GLOBALS['cetech_de_test_wc_orders']              = [];
		$GLOBALS['cetech_de_test_wc_get_orders_omit_ids'] = [];
		$this->now       = new \DateTimeImmutable( '2026-12-25 09:00:00', new \DateTimeZone( 'UTC' ) );
		$this->returns   = new InMemoryReturnStore();
		$this->shipments = ShipmentCreationFixtures::repository();
		$this->policies  = new ReturnPolicyHistory();
		$this->service   = new ReturnService( $this->returns, $this->shipments, fn (): \DateTimeImmutable => $this->now );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_is_admin'], $GLOBALS['cetech_de_test_logged_in'] );
		$_POST = [];
		$_GET  = [];
		parent::tearDown();
	}

	/** @param array<string, mixed> $order */
	protected function shipment( ShipmentStatus $status = ShipmentStatus::Delivered, array $order = [], ?string $delivered_at = '2026-12-20 10:00:00' ): Shipment {
		$GLOBALS['cetech_de_test_wc_orders'][7] = new class( $order + [ 'id' => 7, 'status' => 'completed', 'currency' => 'GHS', 'total' => '250.00', 'billing_full_name' => 'Ama Test' ] ) extends WC_Order {

			/** @var list<string> */
			public array $notes = [];

			public function add_order_note( $note, $is_customer_note = 0, $added_by_user = false ) {
				$this->notes[] = $note . ( $is_customer_note ? ' (to customer)' : '' );

				return 1;
			}
		};

		return $this->shipments->ensureCompleteAggregate(
			Shipment::create( 7, 'g1', $status, 'in_warehouse', 'delivery', currency_code: 'GHS', delivered_at: $delivered_at ),
			[ ShipmentItem::create( 0, 7, self::DRILL, 2, 10, null, 'Drill <b>X</b>' ), ShipmentItem::create( 0, 7, self::LADDER, 1, 11, null, 'Ladder' ) ]
		)->shipment;
	}

	/** @param array<int, int> $quantities */
	protected function record( Shipment $shipment, array $quantities = [ self::DRILL => 1 ], ReturnReason $reason = ReturnReason::Damaged, ReturnMethod $method = ReturnMethod::CustomerBrings, string $to_customer = '', string $to_staff = '', ReturnPayer $payer = ReturnPayer::Shop ): GoodsReturn {
		return $this->service->record( $shipment->id, $reason->value, $method->value, $payer, $quantities, $to_customer, $to_staff, 9 );
	}

	protected function assert_refused( string $reason, callable $step ): void {
		try {
			$step();
			self::fail( 'It should be refused: ' . $reason );
		} catch ( \CetechDeliveryEngine\Application\Returns\ReturnRefused $refused ) {
			self::assertSame( $reason, $refused->reason );
		}
	}

	/** @return list<string> */
	protected function order_notes(): array {
		return $GLOBALS['cetech_de_test_wc_orders'][7]->notes;
	}
}
