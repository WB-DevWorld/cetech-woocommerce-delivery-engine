<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\PublicPayloadGuard;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;
use CetechDeliveryEngine\Tests\Support\Rest\RestApiHarness;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Item 6 of the L7 brief and constitution §15: no supplier, origin, logistics-profile id, internal
 * cost, rate-card id or code, private or internal note, customer delivery address, matching
 * location or internal group id in any payload, by key or by value.
 */
final class PublicPayloadPrivacyTest extends RestTestCase {

	/**
	 * @return iterable<string, array{0: string}>
	 */
	public static function payload_paths(): iterable {
		yield 'order delivery block' => [ '/cetech-de/v1/orders/' . RestOrderFixtures::ORDER_ID . '/delivery' ];
		yield 'shipments list' => [ '/cetech-de/v1/shipments' ];
		yield 'shipment detail' => [ 'detail' ];
		yield 'delivery options' => [ '/cetech-de/v1/delivery-options' ];
		yield 'delivery setup' => [ '/cetech-de/v1/delivery-setup' ];
		yield 'product delivery' => [ '/cetech-de/v1/products/10/delivery' ];
	}

	#[DataProvider( 'payload_paths' )]
	public function test_no_private_key_or_value_in_any_payload( string $path ): void {
		$api                                         = new RestApiHarness();
		$api->orders[ RestOrderFixtures::ORDER_ID ] = RestOrderFixtures::order();
		[ $first ]                                   = RestOrderFixtures::store_shipments( $api->shipments );
		$response = $api->get( 'detail' === $path ? '/cetech-de/v1/shipments/' . $first->id : $path );

		self::assertSame( 200, $response->get_status() );
		$payload = $response->get_data();
		self::assertNotEmpty( $payload );
		self::assertSame( [], PublicPayloadGuard::violations( $payload ) );
		$json = (string) wp_json_encode( $payload );
		foreach ( [ ...RestOrderFixtures::private_values(), 'INTERNAL-CODE', 'Internal name', 'private-tax-class' ] as $private ) {
			self::assertStringNotContainsString( $private, $json, $path );
		}
		foreach ( [ 'supplier', 'origin', 'logistics', 'rate_card', 'internal_cost', 'private_note', 'public_note', 'delivery_address', 'matching', 'idempotency', 'group_id', 'zone_id', 'rule_id', 'recipient' ] as $key ) {
			self::assertStringNotContainsString( '"' . $key, $json, $path );
		}
	}

	public function test_the_guard_finds_private_keys_at_any_depth(): void {
		$violations = PublicPayloadGuard::violations(
			[
				'groups' => [
					[ 'group_ref' => 'ok', 'supplier_id' => 5 ],
					[ 'pickup_location' => [ 'address' => 'Store', 'delivery_address' => [ 'address_1' => 'x' ] ] ],
				],
				'internal_cost'    => '1',
				'rate_card_code'   => 'x',
				'cetech_de_group_id' => 'x',
				'timezone'         => 'Africa/Accra',
			]
		);

		self::assertSame(
			[ 'groups.0.supplier_id', 'groups.1.pickup_location.delivery_address', 'groups.1.pickup_location.delivery_address.address_1', 'internal_cost', 'rate_card_code', 'cetech_de_group_id' ],
			$violations
		);
	}

	public function test_every_published_schema_key_passes_the_guard(): void {
		$keys    = [];
		$schemas = RestSchemas::components();
		$collect = static function ( array $schema ) use ( &$collect, &$keys ): void {
			foreach ( $schema['properties'] ?? [] as $name => $property ) {
				$keys[] = (string) $name;
				$collect( $property );
			}
			if ( isset( $schema['items'] ) ) {
				$collect( $schema['items'] );
			}
		};
		foreach ( $schemas as $schema ) {
			$collect( $schema );
		}

		self::assertNotEmpty( $keys );
		foreach ( array_unique( $keys ) as $key ) {
			self::assertFalse( PublicPayloadGuard::forbidden_key( $key ), $key );
		}
	}

	public function test_a_payload_carrying_a_private_key_is_blocked_with_500(): void {
		$controller = new class( new \CetechDeliveryEngine\Presentation\Rest\RestAuthorization( new \CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter( new class() implements \CetechDeliveryEngine\Presentation\Rest\RateLimit\RateLimitStore {
			public function increment( string $key, int $ttl_seconds ): ?int {
				return 1;
			}
		} ) ) ) extends \CetechDeliveryEngine\Presentation\Rest\Controllers\RestReadController {
			public function register_routes(): void {
			}
			public function leak(): \WP_REST_Response|\WP_Error {
				return self::respond( [ 'shipments' => [ [ 'id' => 1, 'origin_id' => 7 ] ] ] );
			}
			protected function schema_title(): string {
				return 'x';
			}
			protected function item_schema(): array {
				return [ 'type' => 'object', 'properties' => [] ];
			}
		};
		$result = $controller->leak();

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( RestErrors::UNAVAILABLE, $result->get_error_code() );
		self::assertSame( 500, $result->get_error_data()['status'] );
	}
}
