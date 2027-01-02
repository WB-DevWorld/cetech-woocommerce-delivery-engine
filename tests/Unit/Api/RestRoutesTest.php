<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Presentation\Rest\RequestIds;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestResponseDecorator;
use CetechDeliveryEngine\Tests\Support\Rest\RestApiHarness;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;

/**
 * The registered `cetech-de/v1` routes, end to end through the permission and route callbacks.
 */
final class RestRoutesTest extends RestTestCase {

	private RestApiHarness $api;

	protected function setUp(): void {
		parent::setUp();
		$this->api = new RestApiHarness();
	}

	public function test_every_route_has_one_method_a_permission_and_a_schema(): void {
		$routes = $this->api->routes();

		self::assertSame(
			[
				'cetech-de/v1/orders/(?P<id>[\d]+)/delivery'   => 'GET',
				'cetech-de/v1/shipments'                       => 'GET',
				'cetech-de/v1/shipments/(?P<id>[\d]+)'         => 'GET',
				'cetech-de/v1/shipments/(?P<id>[\d]+)/status'  => 'POST',
				'cetech-de/v1/shipments/(?P<id>[\d]+)/tracking' => 'POST',
				'cetech-de/v1/orders/(?P<id>[\d]+)/shipments'  => 'POST',
				'cetech-de/v1/delivery-options'                => 'GET',
				'cetech-de/v1/delivery-setup'                  => 'GET',
				'cetech-de/v1/products/(?P<id>[\d]+)/delivery' => 'GET',
				'cetech-de/v1/product-fees'                    => 'POST',
				'cetech-de/v1/product-fees/read'               => 'GET',
			],
			array_map( static fn ( array $args ): string => $args[0]['methods'], $routes )
		);
		foreach ( $routes as $route => $args ) {
			self::assertCount( 1, array_filter( $args, 'is_int', ARRAY_FILTER_USE_KEY ), $route );
			self::assertIsCallable( $args[0]['permission_callback'], $route );
			self::assertIsCallable( $args['schema'], $route );
			$schema = ( $args['schema'] )();
			self::assertSame( 'http://json-schema.org/draft-04/schema#', $schema['$schema'] );
			self::assertSame( 'object', $schema['type'] );
			self::assertNotEmpty( $schema['properties'] );
		}
	}

	public function test_order_delivery_route_returns_the_block_or_404(): void {
		$this->api->orders[ RestOrderFixtures::ORDER_ID ] = RestOrderFixtures::order();

		$found = $this->api->get( '/cetech-de/v1/orders/' . RestOrderFixtures::ORDER_ID . '/delivery' );
		self::assertSame( 200, $found->get_status() );
		self::assertSame( [ 901, 902, 903 ], array_column( $found->get_data()['groups'], 'shipping_line_id' ) );

		$missing = $this->api->get( '/cetech-de/v1/orders/404/delivery' );
		self::assertSame( 404, $missing->get_status() );
		self::assertSame( RestErrors::ORDER_NOT_FOUND, $missing->get_data()['code'] );
	}

	public function test_staff_routes_refuse_anonymous_and_customers_before_reading(): void {
		$this->api->orders[ RestOrderFixtures::ORDER_ID ] = RestOrderFixtures::order();
		$paths = [ '/cetech-de/v1/orders/' . RestOrderFixtures::ORDER_ID . '/delivery', '/cetech-de/v1/shipments', '/cetech-de/v1/shipments/1', '/cetech-de/v1/delivery-setup', '/cetech-de/v1/products/10/delivery' ];

		$this->api->user_id = 0;
		foreach ( $paths as $path ) {
			self::assertSame( 401, $this->api->get( $path )->get_status(), $path );
		}
		$this->api->user_id = 7;
		$this->api->caps    = [ 'read' ];
		foreach ( $paths as $path ) {
			$response = $this->api->get( $path );
			self::assertSame( 403, $response->get_status(), $path );
			self::assertSame( RestErrors::FORBIDDEN, $response->get_data()['code'], $path );
		}
	}

	public function test_shipments_list_sends_paging_headers_and_a_cursor(): void {
		for ( $n = 1; $n <= 3; $n++ ) {
			$this->api->shipments->create( RestOrderFixtures::shipment( 2000 + $n, 'in_warehouse|delivery|' . $n, ShipmentStatus::InTransit, $n ) );
		}
		$first = $this->api->get( '/cetech-de/v1/shipments', [ 'per_page' => 2 ] );

		self::assertSame( 200, $first->get_status() );
		self::assertSame( '3', $first->get_headers()['X-WP-Total'] ?? null );
		self::assertSame( '2', $first->get_headers()['X-WP-TotalPages'] ?? null );
		self::assertCount( 2, $first->get_data()['shipments'] );
		self::assertIsString( $first->get_data()['next_cursor'] );

		$second = $this->api->get( '/cetech-de/v1/shipments', [ 'per_page' => 2, 'cursor' => $first->get_data()['next_cursor'] ] );
		self::assertCount( 1, $second->get_data()['shipments'] );
		self::assertNull( $second->get_data()['next_cursor'] );
		self::assertSame( [ 'in_transit' ], array_column( $second->get_data()['shipments'], 'status' ) );
	}

	public function test_shipments_list_refuses_a_bad_changed_since_with_400(): void {
		$response = $this->api->get( '/cetech-de/v1/shipments', [ 'changed_since' => '28/11/2026' ] );

		self::assertSame( 400, $response->get_status() );
		self::assertSame( 'cetech_de_rest_invalid_changed_since', $response->get_data()['code'] );
	}

	public function test_shipment_item_route_returns_the_detail_or_404(): void {
		[ $first ] = RestOrderFixtures::store_shipments( $this->api->shipments );

		$found = $this->api->get( '/cetech-de/v1/shipments/' . $first->id );
		self::assertSame( 200, $found->get_status() );
		self::assertSame( '50386-D1', $found->get_data()['shipment_number'] );
		self::assertArrayHasKey( 'items', $found->get_data() );

		self::assertSame( RestErrors::SHIPMENT_NOT_FOUND, $this->api->get( '/cetech-de/v1/shipments/999' )->get_data()['code'] );
	}

	public function test_delivery_options_are_public_paged_and_rate_limited(): void {
		$this->api->user_id = 0;
		$this->api->caps    = [];

		$response = $this->api->get( '/cetech-de/v1/delivery-options' );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( [ [ 'id' => 2, 'label' => 'Next Day', 'description' => null ], [ 'id' => 1, 'label' => 'Standard Delivery', 'description' => 'Two to four days' ] ], $response->get_data()['delivery_options'] );
		self::assertSame( '2', $response->get_headers()['X-WP-Total'] ?? null );
		self::assertSame( '1', $response->get_headers()['X-WP-TotalPages'] ?? null );

		$this->api->get( '/cetech-de/v1/delivery-options' );
		$this->api->get( '/cetech-de/v1/delivery-options' );
		$limited = $this->api->get( '/cetech-de/v1/delivery-options' );
		self::assertSame( 429, $limited->get_status() );
		self::assertSame( RestErrors::RATE_LIMITED, $limited->get_data()['code'] );
		self::assertSame( 60, $limited->get_data()['data']['retry_after'] );
	}

	public function test_case_variants_of_the_public_route_share_one_budget_and_keep_the_error_contract(): void {
		$this->api->user_id = 0;
		$variants          = [ '/cetech-de/v1/delivery-options', '/cetech-de/v1/Delivery-Options', '/CETECH-DE/V1/DELIVERY-OPTIONS', '/Cetech-De/v1/delivery-OPTIONS' ];
		$statuses          = [];
		$last              = null;
		foreach ( $variants as $path ) {
			$last       = $this->api->get( $path );
			$statuses[] = $last->get_status();
		}

		self::assertSame( [ 200, 200, 200, 429 ], $statuses, 'WordPress routes every spelling to the same handler; the budget must follow.' );
		self::assertCount( 1, $this->api->counters->counts, 'One counter for the route, so case variants write no new rows.' );

		$decorator = new RestResponseDecorator( new RequestIds( static fn (): string => 'fixed-request-id-02' ) );
		$decorator->decorate( $last, null, self::request( '/Cetech-De/v1/delivery-OPTIONS' ) );
		self::assertSame( '60', $last->get_headers()['Retry-After'] ?? null );
		self::assertSame( 'fixed-request-id-02', $last->get_headers()['X-Request-ID'] ?? null );
		self::assertSame( 'fixed-request-id-02', $last->get_data()['data']['request_id'] ?? null );
	}

	public function test_delivery_options_refuse_out_of_range_paging(): void {
		self::assertSame( 400, $this->api->get( '/cetech-de/v1/delivery-options', [ 'per_page' => 500 ] )->get_status() );
	}
}
