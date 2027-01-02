<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

use CetechDeliveryEngine\Application\Api\DeliveryOptions\DeliveryOptionsReadModel;
use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliverySetupReadModel;
use CetechDeliveryEngine\Application\Api\Idempotency\IdempotentWrites;
use CetechDeliveryEngine\Application\Api\OrderDelivery\OrderDeliveryBlockReader;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentChangeCursor;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentChangeFeed;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentPublicView;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentReadModel;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentWriteModel;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\ProductFees\ProductFeesImport;
use CetechDeliveryEngine\Application\PromiseDates\NullFrozenOrderPromiseReader;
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
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Presentation\Rest\Controllers\DeliveryOptionsController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\DeliverySetupController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\OrderDeliveryController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\ProductDeliveryController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\ProductFeesController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\ShipmentWritesController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\ShipmentsController;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\RateLimitStore;
use CetechDeliveryEngine\Presentation\Rest\RestApi;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Unit\Configuration\Admin\InMemoryAuditLogRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationZoneRepository;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;

/**
 * The real controllers over the real read models, with in-memory data, a capability set the test
 * chooses, and a dispatcher that runs WordPress's order: permission callback, then callback.
 */
final class RestApiHarness {

	public ShipmentRepositoryInterface $shipments;

	public InMemoryDeliveryOfferRepository $offers;

	public InMemoryDestinationZoneRepository $zones;

	public InMemoryIdempotencyStore $idempotency;

	public FeatureFlags $flags;

	public int $now = 1_800_000_000;

	/** @var list<string> */
	public array $caps = [ 'read_private_shop_orders' ];

	public int $user_id = 1;

	public int $budget = PublicRateLimiter::REQUESTS_PER_MINUTE;

	public RestApi $api;

	/** The shop's settings and products for the delivery setup routes. */
	public DeliverySetupFixtures $setup;

	/** @var array<int, mixed> */
	public array $orders = [];

	/** The rate-limit counters, by key. */
	public RateLimitStore $counters;

	public function __construct() {
		$this->shipments = ShipmentCreationFixtures::repository();
		$this->offers    = new InMemoryDeliveryOfferRepository(
			[
				InMemoryDeliveryOfferRepository::row( 1, 'Standard Delivery', 'Two to four days', 10 ),
				InMemoryDeliveryOfferRepository::row( 2, 'Next Day', null, 5 ),
			]
		);
		$this->zones = new InMemoryDestinationZoneRepository();
		$this->zones->save( RestOrderFixtures::area() );
		$references = new \CetechDeliveryEngine\Application\Api\PublicGroupReference( static fn (): string => hash( 'sha256', 'fixture-site-key|site-a' ) );
		$view       = new ShipmentPublicView( $references );
		$counts     = new class() implements RateLimitStore {
			/** @var array<string, int> */
			public array $counts = [];
			public function increment( string $key, int $ttl_seconds ): ?int {
				return $this->counts[ $key ] = ( $this->counts[ $key ] ?? 0 ) + 1;
			}
		};
		$this->counters = $counts;
		$auth = new RestAuthorization(
			new PublicRateLimiter( $counts, static fn (): int => 1_800_000_000, 3, static fn (): string => hash( 'sha256', 'fixture-rate-key|site-a' ) ),
			fn ( string $capability ): bool => in_array( $capability, $this->caps, true ),
			fn (): int => $this->user_id,
			static fn (): bool => false,
			static fn (): string => '203.0.113.9'
		);
		$feed = new class( $this->shipments ) implements ShipmentChangeFeed {
			public function __construct( private readonly ShipmentRepositoryInterface $shipments ) {
			}
			public function count( ?string $since ): int {
				return count( $this->all() );
			}
			public function positions( ?string $since, ?ShipmentChangeCursor $after, int $offset, int $limit ): array {
				$rows = $this->all();
				if ( null !== $after ) {
					$rows   = array_values( array_filter( $rows, static fn ( array $p ): bool => [ $p['updated_at'], $p['id'] ] > [ $after->updated_at, $after->id ] ) );
					$offset = 0;
				}
				return array_slice( $rows, $offset, $limit );
			}
			/** @return list<array{id: int, updated_at: string}> */
			private function all(): array {
				$rows = [];
				foreach ( $this->shipments->list( [], 1, 100 )->items as $shipment ) {
					$rows[] = [ 'id' => $shipment->id, 'updated_at' => '2026-11-20 10:00:00' ];
				}
				usort( $rows, static fn ( array $a, array $b ): int => $a['id'] <=> $b['id'] );
				return $rows;
			}
		};
		$blocks = new OrderDeliveryBlockReader(
			new OrderDeliverySnapshotReader(),
			$this->shipments,
			new NullFrozenOrderPromiseReader(),
			$references,
			$view,
			null,
			fn ( int $id ): mixed => $this->orders[ $id ] ?? false,
			$this->zones
		);
		$this->flags = $flags = new FeatureFlags();
		$flags->set( 'enable_shipment_records', true );
		$context           = new HistoricalOrderShipmentContextFactory( new OrderDeliverySnapshotReader() );
		$planner           = new HistoricalShipmentPlanner();
		$evaluator         = new CodAwaitingShipmentEvaluator( $flags, $context, $planner, $this->shipments, new CodAwaitingShipmentStore() );
		$creation          = new ShipmentService( $flags, $context, $planner, $this->shipments, new ShipmentCreationFailureStore(), new InMemoryAuditLogRepository(), new Logger(), $evaluator );
		$this->idempotency = new InMemoryIdempotencyStore();
		$this->setup       = new DeliverySetupFixtures();
		$this->api         = new RestApi(
			[
				new OrderDeliveryController( $auth, $blocks ),
				new ShipmentsController( $auth, new ShipmentReadModel( $this->shipments, $feed, $view ) ),
				new ShipmentWritesController( $auth, new ShipmentWriteModel( $flags, $this->shipments, new ShipmentStatusService( $this->shipments, new ShipmentOperationsIssueStore() ), new ShipmentTrackingService( $this->shipments ), $creation, $evaluator, new OrderDeliverySnapshotReader(), $view, fn ( int $id ): mixed => $this->orders[ $id ] ?? false ), new IdempotentWrites( $this->idempotency, fn (): int => $this->now ) ),
				new DeliveryOptionsController( $auth, new DeliveryOptionsReadModel( $this->offers ) ),
				new DeliverySetupController( $auth, $this->setup->model( $flags, $this->zones, $this->offers ) ),
				new ProductDeliveryController( $auth, $this->setup->model( $flags, $this->zones, $this->offers ) ),
				new ProductFeesController( $auth, new ProductFeesImport() ),
			]
		);
	}

	/**
	 * @return array<string, array<string, mixed>> Route (as registered) => registration args.
	 */
	public function routes(): array {
		$GLOBALS['cetech_de_test_rest_routes'] = [];
		$this->api->register_routes();
		$routes = [];
		foreach ( $GLOBALS['cetech_de_test_rest_routes'] as $route ) {
			$routes[ $route['namespace'] . $route['route'] ] = $route['args'];
		}

		return $routes;
	}

	/**
	 * @param array<string, mixed> $body
	 */
	public function post( string $path, array $body = [], ?string $key = 'fixture-key-0001' ): \WP_REST_Response {
		return $this->dispatch( 'POST', $path, $body, null === $key ? [] : [ 'Idempotency-Key' => $key ] );
	}

	/**
	 * @param array<string, mixed> $params
	 */
	public function get( string $path, array $params = [] ): \WP_REST_Response {
		return $this->dispatch( 'GET', $path, $params, [] );
	}

	/**
	 * Dispatches like WP_REST_Server: match the route, run the permission callback, then the
	 * callback; a WP_Error becomes the error response shape.
	 *
	 * @param array<string, mixed>  $params
	 * @param array<string, string> $headers
	 */
	private function dispatch( string $method, string $path, array $params, array $headers ): \WP_REST_Response {
		foreach ( $this->routes() as $pattern => $args ) {
			$route = '/' . $pattern;
			if ( 1 !== preg_match( '@^' . $route . '$@i', $path, $matches ) ) { // As WP_REST_Server::match_request_to_handler().
				continue;
			}
			if ( $method !== $args[0]['methods'] ) {
				continue;
			}
			$request = new \WP_REST_Request( $method, $path );
			$request->set_url_params( array_filter( $matches, 'is_string', ARRAY_FILTER_USE_KEY ) );
			foreach ( $headers as $name => $value ) {
				$request->set_header( $name, $value );
			}
			foreach ( $matches as $key => $value ) {
				if ( is_string( $key ) ) {
					$request->set_param( $key, $value );
				}
			}
			foreach ( $params as $key => $value ) {
				$request->set_param( $key, $value );
			}
			$handler = $args[0];
			self::sanitize( $request, $handler['args'] ?? [] );
			$allowed = ( $handler['permission_callback'] )( $request );
			$result  = true === $allowed ? ( $handler['callback'] )( $request ) : $allowed;

			return $result instanceof \WP_Error ? self::error_response( $result ) : $result;
		}

		return new \WP_REST_Response( [ 'code' => 'rest_no_route', 'message' => 'No route.', 'data' => [ 'status' => 404 ] ], 404 );
	}

	/**
	 * WP_REST_Request::sanitize_params() casts every value of a typed argument before the callbacks
	 * run, the ones from the URL included: an `integer` id arrives as an int, not as text.
	 *
	 * @param array<string, array<string, mixed>> $args
	 */
	private static function sanitize( \WP_REST_Request $request, array $args ): void {
		$url = $request->get_url_params();
		foreach ( $args as $name => $arg ) {
			if ( 'integer' !== ( $arg['type'] ?? null ) ) {
				continue;
			}
			if ( isset( $url[ $name ] ) && is_numeric( $url[ $name ] ) ) {
				$url[ $name ] = (int) $url[ $name ];
			}
			if ( is_numeric( $request->get_param( $name ) ) ) {
				$request->set_param( $name, (int) $request->get_param( $name ) );
			}
		}
		$request->set_url_params( $url );
	}

	private static function error_response( \WP_Error $error ): \WP_REST_Response {
		$data = $error->get_error_data();

		return new \WP_REST_Response( [ 'code' => $error->get_error_code(), 'message' => $error->get_error_message(), 'data' => $data ], (int) ( $data['status'] ?? 500 ) );
	}
}
