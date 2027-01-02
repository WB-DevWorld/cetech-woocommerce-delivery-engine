<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\ApiWriteRefusal;
use CetechDeliveryEngine\Application\Api\DeliveryOptions\DeliveryOptionsReadModel;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentChangeRequest;
use CetechDeliveryEngine\Presentation\Rest\Controllers\ShipmentWritesController;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;
use CetechDeliveryEngine\Tests\Support\Rest\RestApiHarness;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;

/**
 * DE-API-003/004: the committed OpenAPI 3.1 document, the registered routes, the route schemas and
 * the real payloads agree. A change to any one without the others fails here.
 */
final class OpenApiDocumentTest extends RestTestCase {

	private const DOCUMENT = 'docs/api/cetech-de-v1.openapi.json';

	/** @var array<string, mixed> */
	private array $doc;

	protected function setUp(): void {
		parent::setUp();
		$raw = file_get_contents( dirname( __DIR__, 3 ) . '/' . self::DOCUMENT );
		self::assertIsString( $raw );
		$doc = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $doc );
		$this->doc = $doc;
	}

	public function test_document_is_openapi_3_1_for_the_namespace(): void {
		self::assertSame( '3.1.0', $this->doc['openapi'] );
		self::assertSame( '{site}/wp-json/cetech-de/v1', $this->doc['servers'][0]['url'] );
		self::assertSame( [ 'wooCommerceKey', 'applicationPassword', 'cookieNonce' ], array_keys( $this->doc['components']['securitySchemes'] ) );
	}

	public function test_paths_and_methods_are_exactly_the_registered_routes(): void {
		$registered = [];
		foreach ( ( new RestApiHarness() )->routes() as $route => $args ) {
			$path                = (string) preg_replace( '/\(\?P<([a-z_]+)>[^)]+\)/', '{$1}', substr( $route, strlen( 'cetech-de/v1' ) ) );
			$registered[ $path ] = [ strtolower( $args[0]['methods'] ) ];
		}

		self::assertSame( $registered, array_map( array_keys( ... ), $this->doc['paths'] ) );
		foreach ( $this->doc['paths'] as $path => $operations ) {
			$operation = $operations[ $registered[ $path ][0] ];
			if ( str_contains( $path, '{id}' ) ) {
				self::assertContains( [ '$ref' => '#/components/parameters/id' ], $operation['parameters'], $path );
			}
			self::assertArrayHasKey( '200', $operation['responses'], $path );
		}
	}

	public function test_components_equal_the_php_schemas(): void {
		$ref      = static fn ( string $name ): array => [ '$ref' => '#/components/schemas/' . $name ];
		$expected = json_decode( (string) wp_json_encode( RestSchemas::components( $ref ) ), true );

		self::assertSame( RestSchemas::COMPONENTS, array_keys( $this->doc['components']['schemas'] ) );
		self::assertSame( $expected, $this->doc['components']['schemas'] );
		// Resolving the references gives back the inline schemas the routes publish.
		self::assertSame( json_decode( (string) wp_json_encode( RestSchemas::delivery_block() ), true ), $this->resolve( $this->doc['components']['schemas']['DeliveryBlock'] ) );
		self::assertSame( json_decode( (string) wp_json_encode( RestSchemas::shipment_list() ), true ), $this->resolve( $this->doc['components']['schemas']['ShipmentList'] ) );
	}

	public function test_each_route_schema_and_response_names_the_right_component(): void {
		$routes = ( new RestApiHarness() )->routes();
		$pairs  = [
			'cetech-de/v1/orders/(?P<id>[\d]+)/delivery' => [ '/orders/{id}/delivery', 'DeliveryBlock', 'DeliveryBlock' ],
			'cetech-de/v1/shipments'                     => [ '/shipments', 'Shipment', 'ShipmentList' ],
			'cetech-de/v1/shipments/(?P<id>[\d]+)'       => [ '/shipments/{id}', 'Shipment', 'Shipment' ],
			'cetech-de/v1/shipments/(?P<id>[\d]+)/status' => [ '/shipments/{id}/status', 'Shipment', 'Shipment' ],
			'cetech-de/v1/shipments/(?P<id>[\d]+)/tracking' => [ '/shipments/{id}/tracking', 'Shipment', 'Shipment' ],
			'cetech-de/v1/orders/(?P<id>[\d]+)/shipments' => [ '/orders/{id}/shipments', 'OrderShipments', 'OrderShipments' ],
			'cetech-de/v1/delivery-options'              => [ '/delivery-options', 'DeliveryOption', 'DeliveryOptionList' ],
			'cetech-de/v1/delivery-setup'                => [ '/delivery-setup', 'DeliverySetup', 'DeliverySetup' ],
			'cetech-de/v1/products/(?P<id>[\d]+)/delivery' => [ '/products/{id}/delivery', 'ProductDelivery', 'ProductDelivery' ],
			'cetech-de/v1/product-fees'                  => [ '/product-fees', 'ProductFeesResult', 'ProductFeesResult' ],
			'cetech-de/v1/product-fees/read'             => [ '/product-fees/read', 'ProductFees', 'ProductFees' ],
		];
		foreach ( $pairs as $route => [ $path, $item, $body ] ) {
			$schema = ( $routes[ $route ]['schema'] )();
			unset( $schema['$schema'], $schema['title'] );
			self::assertSame( $this->resolve( $this->doc['components']['schemas'][ $item ] ), json_decode( (string) wp_json_encode( $schema ), true ), $route );
			self::assertSame( '#/components/schemas/' . $body, $this->doc['paths'][ $path ][ strtolower( $routes[ $route ][0]['methods'] ) ]['responses']['200']['content']['application/json']['schema']['$ref'], $path );
		}
	}

	public function test_route_arguments_match_the_documented_parameters(): void {
		$routes = ( new RestApiHarness() )->routes();

		self::assertSame( [ 'changed_since', 'cursor', 'page', 'per_page' ], array_keys( $routes['cetech-de/v1/shipments'][0]['args'] ) );
		self::assertSame( ShipmentChangeRequest::MAX_PER_PAGE, $routes['cetech-de/v1/shipments'][0]['args']['per_page']['maximum'] );
		self::assertSame( DeliveryOptionsReadModel::MAX_PER_PAGE, $routes['cetech-de/v1/delivery-options'][0]['args']['per_page']['maximum'] );
		self::assertSame( ShipmentChangeRequest::MAX_PER_PAGE, $this->doc['components']['parameters']['per_page']['schema']['maximum'] );
		self::assertSame( ShipmentChangeRequest::DEFAULT_PER_PAGE, $this->doc['components']['parameters']['per_page']['schema']['default'] );
		$shipment_params = array_column( $this->doc['paths']['/shipments']['get']['parameters'], 'name' );
		self::assertSame( [ 'changed_since', 'cursor' ], $shipment_params );

		$product_args = $routes['cetech-de/v1/products/(?P<id>[\d]+)/delivery'][0]['args'];
		unset( $product_args['id'] );
		$documented = [];
		foreach ( array_filter( $this->doc['paths']['/products/{id}/delivery']['get']['parameters'], static fn ( array $p ): bool => isset( $p['name'] ) ) as $parameter ) {
			$documented[ $parameter['name'] ] = [ 'description' => $parameter['description'] ] + $parameter['schema'];
		}
		self::assertEquals( $product_args, $documented );
	}

	public function test_writes_document_the_idempotency_key_the_body_and_every_refusal(): void {
		$routes = ( new RestApiHarness() )->routes();
		$key    = $this->doc['components']['parameters']['idempotency_key'];
		self::assertSame( [ ShipmentWritesController::KEY_HEADER, 'header', true ], [ $key['name'], $key['in'], $key['required'] ] );

		foreach ( [ '/shipments/{id}/status', '/shipments/{id}/tracking', '/orders/{id}/shipments' ] as $path ) {
			$operation = $this->doc['paths'][ $path ]['post'];
			self::assertContains( [ '$ref' => '#/components/parameters/idempotency_key' ], $operation['parameters'], $path );
			self::assertArrayHasKey( ShipmentWritesController::REPLAYED_HEADER, $operation['responses']['200']['headers'], $path );
			foreach ( [ '400', '401', '403', '404', '409', '422', '500' ] as $status ) {
				self::assertArrayHasKey( $status, $operation['responses'], $path );
			}
			self::assertArrayNotHasKey( 'security', $operation, 'A write is never public.' );
		}

		$body = $this->doc['paths']['/shipments/{id}/status']['post']['requestBody']['content']['application/json']['schema'];
		$args = $routes['cetech-de/v1/shipments/(?P<id>[\d]+)/status'][0]['args'];
		unset( $args['id'] );
		self::assertSame( array_keys( $args ), array_keys( $body['properties'] ) );
		self::assertSame( [ 'status' ], $body['required'] );
		foreach ( $args as $name => $arg ) {
			unset( $arg['required'] );
			self::assertEquals( $arg, $body['properties'][ $name ], $name );
		}

		$tracking = $this->doc['paths']['/shipments/{id}/tracking']['post']['requestBody']['content']['application/json']['schema'];
		$args     = $routes['cetech-de/v1/shipments/(?P<id>[\d]+)/tracking'][0]['args'];
		unset( $args['id'] );
		self::assertSame( array_keys( $args ), array_keys( $tracking['properties'] ) );
		self::assertEquals( $args, $tracking['properties'] );

		$text = (string) wp_json_encode( [ $this->doc['paths'], $this->doc['components']['responses'] ] );
		foreach ( ApiWriteRefusal::CODES as $code ) {
			self::assertStringContainsString( $code, $text );
		}
	}

	public function test_errors_security_and_rate_limit_are_documented(): void {
		self::assertSame( RestErrors::CODES, $this->doc['x-error-codes'] );
		self::assertSame( [ [] ], array_map( static fn ( $r ): array => (array) $r, $this->doc['paths']['/delivery-options']['get']['security'] ), 'The public route needs no account.' );
		self::assertArrayNotHasKey( 'security', $this->doc['paths']['/shipments']['get'], 'Staff routes use the document-wide staff security.' );
		self::assertArrayHasKey( '429', $this->doc['paths']['/delivery-options']['get']['responses'] );
		self::assertArrayHasKey( 'Retry-After', $this->doc['components']['responses']['RateLimited']['headers'] );
		self::assertStringContainsString( PublicRateLimiter::REQUESTS_PER_MINUTE . ' requests per minute', $this->doc['paths']['/delivery-options']['get']['description'] );
		self::assertSame( 'cetech_delivery', $this->doc['x-woocommerce-order-extension']['field'] );
	}

	public function test_real_payloads_validate_against_the_documented_schemas(): void {
		$api                                         = new RestApiHarness();
		$api->orders[ RestOrderFixtures::ORDER_ID ] = RestOrderFixtures::order();
		[ $first ]                                   = RestOrderFixtures::store_shipments( $api->shipments );
		$api->user_id                                = 1;

		$cases = [
			'/cetech-de/v1/orders/' . RestOrderFixtures::ORDER_ID . '/delivery' => 'DeliveryBlock',
			'/cetech-de/v1/shipments'                                            => 'ShipmentList',
			'/cetech-de/v1/shipments/' . $first->id                              => 'Shipment',
			'/cetech-de/v1/delivery-options'                                     => 'DeliveryOptionList',
			'/cetech-de/v1/delivery-setup'                                       => 'DeliverySetup',
			'/cetech-de/v1/products/10/delivery'                                 => 'ProductDelivery',
			'/cetech-de/v1/products/20/delivery'                                 => 'ProductDelivery',
			'/cetech-de/v1/products/404/delivery'                                => 'Error',
			'/cetech-de/v1/orders/404/delivery'                                  => 'Error',
		];
		foreach ( $cases as $path => $component ) {
			$payload = json_decode( (string) wp_json_encode( $api->get( $path )->get_data() ), true );
			$payload = 'Error' === $component ? array_replace_recursive( $payload, [ 'data' => [ 'request_id' => 'added-by-the-decorator' ] ] ) : $payload;
			self::assertSame( [], $this->validate( $payload, $this->resolve( $this->doc['components']['schemas'][ $component ] ), $component ), $path );
		}
	}

	public function test_real_write_answers_validate_against_the_documented_schemas(): void {
		$api          = new RestApiHarness();
		$api->caps    = [ 'update_shipment_status', 'manage_shipments' ];
		$api->orders  = [ RestOrderFixtures::ORDER_ID => RestOrderFixtures::order( payment_method: 'cod' ) ];
		$created      = $api->post( '/cetech-de/v1/orders/' . RestOrderFixtures::ORDER_ID . '/shipments' );
		$id           = $created->get_data()['shipments'][0]['id'];
		$changed      = $api->post( '/cetech-de/v1/shipments/' . $id . '/status', [ 'status' => 'processing' ], 'fixture-key-0002' );
		$refused      = $api->post( '/cetech-de/v1/shipments/' . $id . '/status', [ 'status' => 'delivered' ], 'fixture-key-0003' );

		self::assertSame( [ 201, 200, 409 ], [ $created->get_status(), $changed->get_status(), $refused->get_status() ] );
		foreach ( [ [ $created, 'OrderShipments' ], [ $changed, 'Shipment' ], [ $refused, 'Error' ] ] as [ $response, $component ] ) {
			$payload = json_decode( (string) wp_json_encode( $response->get_data() ), true );
			$payload = 'Error' === $component ? array_replace_recursive( $payload, [ 'data' => [ 'request_id' => 'added-by-the-decorator' ] ] ) : $payload;
			self::assertSame( [], $this->validate( $payload, $this->resolve( $this->doc['components']['schemas'][ $component ] ), $component ) );
		}
	}

	/**
	 * @param array<string, mixed> $schema
	 *
	 * @return array<string, mixed>
	 */
	private function resolve( array $schema ): array {
		if ( isset( $schema['$ref'] ) ) {
			return $this->resolve( $this->doc['components']['schemas'][ substr( (string) $schema['$ref'], strlen( '#/components/schemas/' ) ) ] );
		}
		foreach ( [ 'items' ] as $key ) {
			if ( isset( $schema[ $key ] ) ) {
				$schema[ $key ] = $this->resolve( $schema[ $key ] );
			}
		}
		foreach ( $schema['properties'] ?? [] as $name => $property ) {
			$schema['properties'][ $name ] = $this->resolve( $property );
		}

		return $schema;
	}

	/**
	 * A small JSON Schema check: type, enum, pattern, required, properties, items, additionalProperties.
	 *
	 * @param array<string, mixed> $schema
	 *
	 * @return list<string>
	 */
	private function validate( mixed $value, array $schema, string $path ): array {
		$errors = [];
		$types  = (array) ( $schema['type'] ?? [] );
		$actual = match ( true ) {
			null === $value => 'null',
			is_bool( $value ) => 'boolean',
			is_int( $value ) => 'integer',
			is_float( $value ) => 'number',
			is_string( $value ) => 'string',
			is_array( $value ) && ( [] === $value ? in_array( 'array', $types, true ) : array_is_list( $value ) ) => 'array',
			default => 'object',
		};
		if ( [] !== $types && ! in_array( $actual, $types, true ) && ! ( 'integer' === $actual && in_array( 'number', $types, true ) ) ) {
			return [ $path . ': ' . $actual . ' is not ' . implode( '|', $types ) ];
		}
		if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
			$errors[] = $path . ': not in enum';
		}
		if ( isset( $schema['pattern'] ) && is_string( $value ) && 1 !== preg_match( '/' . str_replace( '/', '\/', (string) $schema['pattern'] ) . '/', $value ) ) {
			$errors[] = $path . ': does not match ' . $schema['pattern'];
		}
		if ( 'object' === $actual && is_array( $value ) ) {
			foreach ( $schema['required'] ?? [] as $required ) {
				if ( ! array_key_exists( $required, $value ) ) {
					$errors[] = $path . '.' . $required . ': missing';
				}
			}
			foreach ( $value as $key => $item ) {
				if ( isset( $schema['properties'][ $key ] ) ) {
					array_push( $errors, ...$this->validate( $item, $schema['properties'][ $key ], $path . '.' . $key ) );
				} elseif ( false === ( $schema['additionalProperties'] ?? true ) ) {
					$errors[] = $path . '.' . $key . ': not in the schema';
				}
			}
		}
		if ( 'array' === $actual && is_array( $value ) && isset( $schema['items'] ) ) {
			foreach ( $value as $index => $item ) {
				array_push( $errors, ...$this->validate( $item, $schema['items'], $path . '[' . $index . ']' ) );
			}
		}

		return $errors;
	}
}
