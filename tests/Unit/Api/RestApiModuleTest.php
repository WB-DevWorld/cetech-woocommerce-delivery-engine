<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsPolicyInterface;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentStore;
use CetechDeliveryEngine\Application\Shipment\HistoricalOrderShipmentContextFactory;
use CetechDeliveryEngine\Application\Shipment\HistoricalShipmentPlanner;
use CetechDeliveryEngine\Application\Shipment\ShipmentCreationFailureStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentService;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\Module\RestApiModule;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use CetechDeliveryEngine\Presentation\Rest\RestApi;
use CetechDeliveryEngine\Presentation\Rest\WooCommerceKeyAuthentication;
use CetechDeliveryEngine\Presentation\Rest\WooCommerceOrderResponse;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Support\Rest\DeliverySetupFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\InMemoryDeliveryOfferRepository;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;
use CetechDeliveryEngine\Tests\Unit\Configuration\Admin\InMemoryAuditLogRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationZoneRepository;

/**
 * The switch (rule 6): with `enable_rest_api` off the module adds no route, filter or hook, so the
 * plugin behaves exactly as before; on, it adds exactly its own.
 */
final class RestApiModuleTest extends RestTestCase {

	private const OWN_HOOKS = [ 'rest_api_init', 'rest_post_dispatch', WooCommerceOrderResponse::FILTER, WooCommerceKeyAuthentication::FILTER ];

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options'] = [];
		foreach ( self::OWN_HOOKS as $hook ) {
			unset( $GLOBALS['cetech_de_test_actions'][ $hook ], $GLOBALS['cetech_de_test_filters'][ $hook ] );
		}
	}

	public function test_switch_ships_off(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ RestApiModule::SWITCH ] );
	}

	public function test_switch_off_adds_no_route_filter_or_hook(): void {
		$container = $this->container( false );
		PluginModules::register_all( $container, [ new RestApiModule() ] );
		PluginModules::boot_all( $container, [ new RestApiModule() ] );

		foreach ( self::OWN_HOOKS as $hook ) {
			self::assertArrayNotHasKey( $hook, $GLOBALS['cetech_de_test_actions'] ?? [], $hook );
			self::assertArrayNotHasKey( $hook, $GLOBALS['cetech_de_test_filters'] ?? [], $hook );
		}
		do_action( 'rest_api_init' );
		self::assertSame( [], $GLOBALS['cetech_de_test_rest_routes'] );

		// The WooCommerce order response is left exactly as WooCommerce built it.
		$response = new \WP_REST_Response( [ 'id' => RestOrderFixtures::ORDER_ID ] );
		$filtered = apply_filters( WooCommerceOrderResponse::FILTER, $response, RestOrderFixtures::order(), self::request( '/wc/v3/orders/1' ) );
		self::assertSame( [ 'id' => RestOrderFixtures::ORDER_ID ], $filtered->get_data() );
		self::assertFalse( apply_filters( WooCommerceKeyAuthentication::FILTER, false ) );
		self::assertSame( [], PluginModules::failures( $container )->all() );
	}

	public function test_switch_on_registers_the_routes_and_the_order_block(): void {
		$container = $this->container( true );
		PluginModules::register_all( $container, [ new RestApiModule() ] );
		// Production derives the group-reference key from wp_salt(); the test swaps only that service.
		$container->singleton( PublicGroupReference::class, static fn (): PublicGroupReference => self::references() );
		PluginModules::boot_all( $container, [ new RestApiModule() ] );

		self::assertSame( [], PluginModules::failures( $container )->all() );
		do_action( 'rest_api_init' );
		self::assertSame(
			[ '/orders/(?P<id>[\d]+)/delivery', '/shipments', '/shipments/(?P<id>[\d]+)', '/shipments/(?P<id>[\d]+)/status', '/shipments/(?P<id>[\d]+)/tracking', '/orders/(?P<id>[\d]+)/shipments', '/delivery-options', '/delivery-setup', '/products/(?P<id>[\d]+)/delivery', '/product-fees', '/product-fees/read' ],
			array_column( $GLOBALS['cetech_de_test_rest_routes'], 'route' )
		);
		self::assertSame( [ RestApi::NAMESPACE ], array_values( array_unique( array_column( $GLOBALS['cetech_de_test_rest_routes'], 'namespace' ) ) ) );

		$response = new \WP_REST_Response( [ 'id' => RestOrderFixtures::ORDER_ID ] );
		$filtered = apply_filters( WooCommerceOrderResponse::FILTER, $response, RestOrderFixtures::order(), self::request( '/wc/v3/orders/1' ) );
		self::assertSame( 3, count( $filtered->get_data()[ WooCommerceOrderResponse::FIELD ]['groups'] ?? [] ) );
		self::assertCount( 1, $GLOBALS['cetech_de_test_filters']['rest_post_dispatch'] );
	}

	public function test_registration_needs_nothing_from_an_empty_container(): void {
		$container = new ServiceContainer();
		( new RestApiModule() )->register( $container );
		( new RestApiModule() )->boot( $container );

		self::assertTrue( $container->has( RestApi::class ) );
		self::assertArrayNotHasKey( 'rest_api_init', $GLOBALS['cetech_de_test_actions'] ?? [] );
	}

	private function container( bool $on ): ServiceContainer {
		$flags = new FeatureFlags();
		$flags->set( RestApiModule::SWITCH, $on );
		$container = new ServiceContainer();
		$container->singleton( FeatureFlags::class, static fn (): FeatureFlags => $flags );
		$container->singleton( OrderDeliverySnapshotReader::class, static fn (): OrderDeliverySnapshotReader => new OrderDeliverySnapshotReader() );
		$shipments = ShipmentCreationFixtures::repository();
		$container->singleton( ShipmentRepositoryInterface::class, static fn (): ShipmentRepositoryInterface => $shipments );
		$context   = new HistoricalOrderShipmentContextFactory( new OrderDeliverySnapshotReader() );
		$evaluator = new CodAwaitingShipmentEvaluator( $flags, $context, new HistoricalShipmentPlanner(), $shipments, new CodAwaitingShipmentStore() );
		$container->singleton( CodAwaitingShipmentEvaluator::class, static fn (): CodAwaitingShipmentEvaluator => $evaluator );
		$container->singleton( ShipmentStatusService::class, static fn (): ShipmentStatusService => new ShipmentStatusService( $shipments, new ShipmentOperationsIssueStore() ) );
		$container->singleton( ShipmentTrackingService::class, static fn (): ShipmentTrackingService => new ShipmentTrackingService( $shipments ) );
		$container->singleton( ShipmentService::class, static fn (): ShipmentService => new ShipmentService( $flags, $context, new HistoricalShipmentPlanner(), $shipments, new ShipmentCreationFailureStore(), new InMemoryAuditLogRepository(), new Logger(), $evaluator ) );
		$container->singleton( DeliveryOfferRepositoryInterface::class, static fn (): DeliveryOfferRepositoryInterface => new InMemoryDeliveryOfferRepository() );
		$container->singleton( DestinationZoneRepositoryInterface::class, static fn (): DestinationZoneRepositoryInterface => new InMemoryDestinationZoneRepository() );
		$container->singleton( SiteWideDefaultsPolicyInterface::class, static fn (): SiteWideDefaultsPolicyInterface => new DeliverySetupFixtures() );

		return $container;
	}
}
