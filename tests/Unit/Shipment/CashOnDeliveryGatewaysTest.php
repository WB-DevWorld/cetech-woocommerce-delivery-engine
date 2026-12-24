<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Shipment\CashOnDeliveryGateways;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentQuery;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentStore;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentSubscriber;
use CetechDeliveryEngine\Application\Shipment\HistoricalOrderShipmentContextFactory;
use CetechDeliveryEngine\Application\Shipment\HistoricalShipmentPlanner;
use CetechDeliveryEngine\Application\Shipment\PaidOrderShipmentSubscriber;
use CetechDeliveryEngine\Application\Shipment\ShipmentCreationFailureStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentService;
use CetechDeliveryEngine\Application\Shipping\ShippingRateCalculationGate;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\DeliverySettingsPage;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Unit\Configuration\Admin\InMemoryAuditLogRepository;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

require_once dirname( __DIR__, 2 ) . '/stubs/woocommerce-gateway-stub.php';

final class CashOnDeliveryGatewaysTest extends TestCase {

	/** WooCommerce stamps this by itself when a non-`cod` order reaches Processing. */
	private const STAMPED = '2026-12-21 12:00:00';

	private CashOnDeliveryGateways $gateways;

	private ShipmentRepositoryInterface $shipments;

	private CodAwaitingShipmentStore $store;

	private CodAwaitingShipmentEvaluator $evaluator;

	private ShipmentService $service;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options']   = [];
		$GLOBALS['cetech_de_test_filters']   = [];
		$GLOBALS['cetech_de_test_wc_orders'] = [];
		$GLOBALS['cetech_de_test_caps']      = [];
		$GLOBALS['cetech_de_test_is_admin']  = true;
		$GLOBALS['cetech_de_test_logged_in'] = true;
		$GLOBALS['cetech_de_test_wc']        = $this->woocommerce_with(
			new \WC_Gateway_COD( 'cod', 'Cash on delivery' ),
			new \WC_Gateway_COD( 'zone_cod', 'Cash on delivery by zone' ),
			new \WC_Payment_Gateway( 'momo_at_door', 'MoMo at the door' ),
			new \WC_Payment_Gateway( 'paystack', 'Paystack' )
		);

		$flags = new FeatureFlags();
		$flags->set( 'enable_shipment_records', true );

		$factory         = new HistoricalOrderShipmentContextFactory( new OrderDeliverySnapshotReader() );
		$planner         = new HistoricalShipmentPlanner();
		$this->gateways  = new CashOnDeliveryGateways();
		$this->shipments = ShipmentCreationFixtures::repository();
		$this->store     = new CodAwaitingShipmentStore();
		$this->evaluator = new CodAwaitingShipmentEvaluator( $flags, $factory, $planner, $this->shipments, $this->store, $this->gateways );
		$this->service   = new ShipmentService(
			$flags,
			$factory,
			$planner,
			$this->shipments,
			new ShipmentCreationFailureStore(),
			new InMemoryAuditLogRepository(),
			new Logger(),
			$this->evaluator
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_wc'], $GLOBALS['cetech_de_test_filters'] );
		$_POST = [];
		parent::tearDown();
	}

	public function test_core_and_extending_gateways_are_recognised_without_setup(): void {
		self::assertTrue( $this->gateways->includes( 'cod' ) );
		self::assertTrue( $this->gateways->includes( ' COD ' ) );
		self::assertTrue( $this->gateways->includes( 'zone_cod' ) );
	}

	public function test_other_methods_are_not_guessed_from_their_name(): void {
		self::assertFalse( $this->gateways->includes( 'paystack' ) );
		self::assertFalse( $this->gateways->includes( 'momo_at_door' ) );
		self::assertFalse( $this->gateways->includes( 'cod_unknown_plugin' ) );
		self::assertFalse( $this->gateways->includes( '' ) );
	}

	public function test_chosen_and_filtered_methods_are_recognised(): void {
		$this->gateways->save_chosen( [ 'momo_at_door', 'not_installed', 'cod' ] );
		add_filter( CashOnDeliveryGateways::FILTER, static fn ( array $ids ): array => [ ...$ids, 'pos_on_delivery' ] );

		self::assertSame( [ 'momo_at_door' ], get_option( CashOnDeliveryGateways::OPTION_NAME ) );
		self::assertTrue( $this->gateways->includes( 'momo_at_door' ) );
		self::assertTrue( $this->gateways->includes( 'pos_on_delivery' ) );
		self::assertFalse( $this->gateways->includes( 'paystack' ) );
	}

	public function test_core_is_recognised_when_woocommerce_gateways_are_unavailable(): void {
		$GLOBALS['cetech_de_test_wc'] = null;

		self::assertTrue( $this->gateways->includes( 'cod' ) );
		self::assertFalse( $this->gateways->includes( 'zone_cod' ) );
		self::assertSame( [], $this->gateways->installed() );
	}

	public function test_saving_keeps_a_chosen_method_whose_plugin_is_switched_off(): void {
		$this->gateways->save_chosen( [ 'momo_at_door' ] );
		$GLOBALS['cetech_de_test_wc'] = $this->woocommerce_with( new \WC_Payment_Gateway( 'paystack', 'Paystack' ) );

		$this->gateways->save_chosen( [] );

		self::assertTrue( $this->gateways->includes( 'momo_at_door' ) );
	}

	public function test_stamped_paid_date_does_not_create_the_shipment_and_queues_the_order(): void {
		$this->gateways->save_chosen( [ 'momo_at_door' ] );

		foreach ( [ 5201 => 'momo_at_door', 5202 => 'zone_cod' ] as $order_id => $method ) {
			$order = $this->delivery_order( $order_id, $method, 'processing', self::STAMPED );

			( new PaidOrderShipmentSubscriber( $this->service ) )->handle_paid_status( $order_id, $order );

			self::assertSame( [], $this->shipments->findByOrderId( $order_id ), $method );
			self::assertTrue( $this->store->is_awaiting( $order ), $method );
		}

		$items = ( new CodAwaitingShipmentQuery( $this->store, $this->evaluator ) )->list();
		self::assertSame( [ 5201, 5202 ], array_column( $items, 'order_id' ) );
		self::assertSame( 'momo_at_door', $items[0]['payment_method_label'] );
	}

	public function test_staff_creation_clears_the_queue(): void {
		$order = $this->delivery_order( 5203, 'zone_cod', 'processing', self::STAMPED );
		$this->evaluator->sync( $order );
		self::assertTrue( $this->store->is_awaiting( $order ) );

		$result = $this->service->create_from_historical_order_for_staff( $order, 3 );

		self::assertSame( ShipmentCreationOutcome::Created, $result->outcome );
		self::assertFalse( $this->store->is_awaiting( $order ) );
	}

	public function test_confirmed_money_still_creates_exactly_one_shipment(): void {
		$order      = $this->delivery_order( 5204, 'zone_cod', 'processing', self::STAMPED );
		$subscriber = new PaidOrderShipmentSubscriber( $this->service );

		// WooCommerce fires the status hook before woocommerce_payment_complete.
		$subscriber->handle_paid_status( 5204, $order );
		$subscriber->handle_payment_complete( 5204 );
		$order->set_status( 'completed' );
		$subscriber->handle_paid_status( 5204, $order );

		self::assertCount( 1, $this->shipments->findByOrderId( 5204 ) );
		self::assertFalse( $this->store->is_awaiting( $order ) );
	}

	public function test_completed_order_counts_as_paid_and_finished(): void {
		$order = $this->delivery_order( 5205, 'zone_cod', 'completed', self::STAMPED );

		self::assertSame( ShipmentCreationOutcome::OrderAlreadyCompleted, $this->service->create_for_paid_order( $order )->outcome );
		self::assertSame( [], $this->shipments->findByOrderId( 5205 ) );
	}

	public function test_staff_retry_is_not_blocked_by_the_stamped_date_rule(): void {
		$order = $this->delivery_order( 5206, 'zone_cod', 'processing', self::STAMPED );

		$result = $this->service->create_for_paid_order( $order, ShipmentEventSource::Retry );

		self::assertSame( ShipmentCreationOutcome::Created, $result->outcome );
	}

	public function test_online_and_core_methods_keep_their_paid_date_behaviour(): void {
		foreach ( [ 5207 => 'paystack', 5208 => 'cod' ] as $order_id => $method ) {
			$order = $this->delivery_order( $order_id, $method, 'processing', self::STAMPED );

			self::assertSame( ShipmentCreationOutcome::Created, $this->service->create_for_paid_order( $order )->outcome, $method );
			self::assertFalse( $this->store->is_awaiting( $order ), $method );
		}
	}

	public function test_on_hold_orders_reach_the_queue(): void {
		$GLOBALS['cetech_de_test_actions'] = [];
		$subscriber                        = new CodAwaitingShipmentSubscriber( $this->evaluator );
		$subscriber->register();

		self::assertArrayHasKey( 'woocommerce_order_status_on-hold', $GLOBALS['cetech_de_test_actions'] );

		$order = $this->delivery_order( 5209, 'cod', 'on-hold', null );
		$subscriber->handle_status( 5209, $order );

		self::assertTrue( $this->store->is_awaiting( $order ) );
	}

	public function test_settings_list_installed_methods_and_save_the_choice(): void {
		$page = $this->settings_page();

		ob_start();
		( new ReflectionMethod( $page, 'render_cash_on_delivery_methods' ) )->invoke( $page );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Cash on delivery by zone (always included)', $html );
		self::assertMatchesRegularExpression( '/value="momo_at_door"\s+\/>/', $html );
		self::assertMatchesRegularExpression( '/value="zone_cod"[^>]*checked[^>]*disabled/', $html );

		$this->submit( $page, [ 'cash_on_delivery_present' => '1', 'cash_on_delivery_methods' => [ 'momo_at_door' ] ] );
		self::assertTrue( $this->gateways->includes( 'momo_at_door' ) );

		$this->submit( $page, [] );
		self::assertTrue( $this->gateways->includes( 'momo_at_door' ), 'a form without the field changes nothing' );

		$this->submit( $page, [ 'cash_on_delivery_present' => '1' ] );
		self::assertFalse( $this->gateways->includes( 'momo_at_door' ) );
	}

	private function settings_page(): DeliverySettingsPage {
		$flags        = new FeatureFlags();
		$requirements = new Requirements();

		return new DeliverySettingsPage(
			$flags,
			$requirements,
			$this->createStub( RateCardRepositoryInterface::class ),
			new ShippingRateCalculationGate( $flags, $requirements ),
			new AdminActionHandler( new AdminNoticeService() ),
			cash_on_delivery: $this->gateways
		);
	}

	/** @param array<string, mixed> $fields */
	private function submit( DeliverySettingsPage $page, array $fields ): void {
		$GLOBALS['cetech_de_test_caps']['manage_delivery_settings'] = true;
		$_POST = $fields + [
			'cetech_de_action' => 'cetech_de_save_delivery_settings',
			'cetech_de_nonce'  => 'test-nonce-cetech_de_save_delivery_settings',
		];

		try {
			$page->handle_actions();
			self::fail( 'The settings form was not handled.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'cetech_de_test_redirect', $exception->getMessage() );
		}
	}

	private function delivery_order( int $order_id, string $method, string $status, ?string $date_paid ): \WC_Order {
		$group_id = 'international|delivery|12';
		$line     = ShipmentCreationFixtures::line( $group_id );

		return ShipmentCreationFixtures::paid_order(
			$order_id,
			[ ShipmentCreationFixtures::product_item_from_line( $line ) ],
			[ ShipmentCreationFixtures::wc_shipping_line( $group_id ) ],
			ShipmentCreationFixtures::package( [ ShipmentCreationFixtures::group( $group_id ) ] ),
			true,
			$status,
			$date_paid,
			$method
		);
	}

	private function woocommerce_with( \WC_Payment_Gateway ...$gateways ): object {
		return new class( $gateways ) {
			/** @param array<int, \WC_Payment_Gateway> $gateways */
			public function __construct( private array $gateways ) {
			}

			public function payment_gateways(): object {
				$list = $this->gateways;

				return new class( $list ) {
					/** @param array<int, \WC_Payment_Gateway> $list */
					public function __construct( private array $list ) {
					}

					/** @return array<string, \WC_Payment_Gateway> */
					public function payment_gateways(): array {
						return array_column( $this->list, null, 'id' );
					}
				};
			}
		};
	}
}
