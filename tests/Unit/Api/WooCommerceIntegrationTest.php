<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\OrderDelivery\OrderDeliveryBlockReader;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentPublicView;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\NullFrozenOrderPromiseReader;
use CetechDeliveryEngine\Presentation\Rest\WooCommerceKeyAuthentication;
use CetechDeliveryEngine\Presentation\Rest\WooCommerceOrderResponse;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The two WooCommerce touch points: the delivery block on WooCommerce's order response, and
 * WooCommerce REST key authentication scoped to `cetech-de/` request URIs only.
 */
final class WooCommerceIntegrationTest extends RestTestCase {

	/**
	 * @return iterable<string, array{0: string, 1: string, 2: bool}>
	 */
	public static function request_uris(): iterable {
		yield 'own namespace' => [ '/wp-json/cetech-de/v1/shipments?changed_since=2026-11-28T00:00:00Z', '', true ];
		yield 'own namespace, other case' => [ '/wp-json/CETECH-DE/v1/shipments', '', true ];
		yield 'own namespace in a subdirectory install' => [ '/shop/wp-json/cetech-de/v1/orders/5/delivery', '/shop/', true ];
		yield 'own namespace with PATHINFO permalinks' => [ '/index.php/wp-json/cetech-de/v1/shipments', '', true ];
		yield 'own namespace through rest_route' => [ '/?rest_route=/cetech-de/v1/shipments', '', true ];
		yield 'own namespace through encoded rest_route' => [ '/index.php?rest_route=%2Fcetech-de%2Fv1%2Fshipments', '', true ];
		yield 'a subdirectory path on a root install' => [ '/shop/wp-json/cetech-de/v1/orders/5/delivery', '', false ];
		yield 'own segment deeper in another route' => [ '/wp-json/other/v1/greedy/wp-json/cetech-de/v1/x', '', false ];
		yield 'own segment inside another rest_route' => [ '/?rest_route=/other/v1/x/cetech-de/v1', '', false ];
		yield 'rest_route without its leading slash' => [ '/?rest_route=cetech-de/v1/shipments', '', false ];
		yield 'rest_route wins over the path, as in WordPress' => [ '/wp-json/cetech-de/v1/x?rest_route=/wp/v2/users', '', false ];
		yield 'a look-alike namespace' => [ '/wp-json/cetech-de-evil/v1/x', '', false ];
		yield 'a look-alike rest_route' => [ '/?rest_route=/cetech-dex/v1', '', false ];
		yield 'core users route' => [ '/wp-json/wp/v2/users', '', false ];
		yield 'namespace only in another query value' => [ '/wp-json/wp/v2/users?next=/wp-json/cetech-de/v1/', '', false ];
		yield 'site page' => [ '/cetech-de/v1/', '', false ];
		yield 'empty' => [ '', '', false ];
	}

	#[DataProvider( 'request_uris' )]
	public function test_key_authentication_matches_only_routes_that_start_with_the_own_namespace( string $uri, string $home_path, bool $expected ): void {
		$auth = new WooCommerceKeyAuthentication( static fn (): string => $uri, static fn (): string => 'wp-json', static fn (): string => $home_path );

		self::assertSame( $expected, $auth->filter( false ) );
	}

	public function test_key_authentication_keeps_woocommerces_own_answer(): void {
		$auth = new WooCommerceKeyAuthentication( static fn (): string => '/wp-json/wc/v3/orders', static fn (): string => 'wp-json' );

		self::assertTrue( $auth->filter( true ), 'WooCommerce routes stay authenticated.' );
		self::assertFalse( ( new WooCommerceKeyAuthentication( static fn (): string => '/wp-json/wp/v2/posts', static fn (): string => 'wp-json' ) )->filter( false ) );
	}

	public function test_key_authentication_follows_a_custom_rest_prefix(): void {
		$auth = new WooCommerceKeyAuthentication( static fn (): string => '/api/cetech-de/v1/shipments', static fn (): string => '/api/', static fn (): string => '/' );

		self::assertTrue( $auth->filter( false ) );
		self::assertFalse( ( new WooCommerceKeyAuthentication( static fn (): string => '/wp-json/cetech-de/v1/shipments', static fn (): string => 'api', static fn (): string => '/' ) )->filter( false ) );
	}

	public function test_key_authentication_reads_request_uri_by_default(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/cetech-de/v1/delivery-options';

		// The home path comes from home_url(); the test stub's home is the site root.
		self::assertTrue( ( new WooCommerceKeyAuthentication( null, static fn (): string => 'wp-json' ) )->filter( false ) );
	}

	public function test_order_response_gains_the_block_under_cetech_delivery(): void {
		$response = new \WP_REST_Response( [ 'id' => RestOrderFixtures::ORDER_ID, 'shipping_lines' => [] ] );
		$this->response_filter()->filter( $response, RestOrderFixtures::order(), self::request( '/wc/v3/orders/' . RestOrderFixtures::ORDER_ID ) );
		$data = $response->get_data();

		self::assertSame( [ 'id', 'shipping_lines', 'cetech_delivery' ], array_keys( $data ) );
		self::assertSame( 1, $data['cetech_delivery']['version'] );
		self::assertSame( [ 901, 902, 903 ], array_column( $data['cetech_delivery']['groups'], 'shipping_line_id' ) );
	}

	public function test_order_response_honours_fields(): void {
		$without = new \WP_REST_Response( [ 'id' => 1 ] );
		$this->response_filter()->filter( $without, RestOrderFixtures::order(), self::request( '/wc/v3/orders', [ '_fields' => 'id,shipping_lines' ] ) );
		self::assertArrayNotHasKey( 'cetech_delivery', $without->get_data() );

		foreach ( [ 'id,cetech_delivery', 'cetech_delivery.groups', [ 'id', 'cetech_delivery' ] ] as $fields ) {
			$with = new \WP_REST_Response( [ 'id' => 1 ] );
			$this->response_filter()->filter( $with, RestOrderFixtures::order(), self::request( '/wc/v3/orders', [ '_fields' => $fields ] ) );
			self::assertArrayHasKey( 'cetech_delivery', $with->get_data() );
		}
	}

	public function test_a_failing_block_never_breaks_the_woocommerce_response(): void {
		$failing = new class() implements FrozenOrderPromiseReader {
			public function for_order( int $order_id ): array {
				throw new \RuntimeException( 'unreadable' );
			}
		};
		$response = new \WP_REST_Response( [ 'id' => 1 ] );
		$this->response_filter( $failing )->filter( $response, RestOrderFixtures::order(), self::request( '/wc/v3/orders/1' ) );

		self::assertSame( [ 'id' => 1, 'cetech_delivery' => null ], $response->get_data() );
	}

	public function test_non_order_objects_and_non_array_data_are_left_alone(): void {
		$response = new \WP_REST_Response( [ 'id' => 1 ] );
		self::assertSame( $response, $this->response_filter()->filter( $response, new \stdClass() ) );
		self::assertSame( [ 'id' => 1 ], $response->get_data() );
		self::assertSame( 'not a response', $this->response_filter()->filter( 'not a response', RestOrderFixtures::order() ) );
	}

	private function response_filter( ?FrozenOrderPromiseReader $promises = null ): WooCommerceOrderResponse {
		return new WooCommerceOrderResponse(
			new OrderDeliveryBlockReader(
				new OrderDeliverySnapshotReader(),
				ShipmentCreationFixtures::repository(),
				$promises ?? new NullFrozenOrderPromiseReader(),
				self::references(),
				new ShipmentPublicView( self::references() )
			)
		);
	}
}
