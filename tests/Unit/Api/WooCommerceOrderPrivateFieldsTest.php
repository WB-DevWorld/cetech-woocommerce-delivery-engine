<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Bootstrap\DataLifecycleManifest;
use CetechDeliveryEngine\Presentation\Rest\WooCommerceOrderPrivateFields;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;

/** What WooCommerce's own order API may show of the plugin's hidden order fields. */
final class WooCommerceOrderPrivateFieldsTest extends RestTestCase {

	private const ORDER_RECORD = '_cetech_de_delivery_quote_snapshot';
	private const LINE_RECORD  = '_cetech_de_delivery_snapshot';

	public function test_an_order_keeps_what_the_bridge_reads_and_nothing_else_of_ours(): void {
		$data = $this->answer( 'filter_order' );

		self::assertSame(
			[ '_other_plugin', self::ORDER_RECORD, '_cetech_de_order_delivery_snapshot_version', '_cetech_de_shipment_creation_state', '_cetech_de_cod_awaiting_shipment' ],
			array_column( $data['meta_data'], 'key' )
		);
		self::assertSame( [ self::LINE_RECORD, 'Size' ], array_column( $data['line_items'][0]['meta_data'], 'key' ) );
		self::assertSame( [], $data['shipping_lines'][0]['meta_data'] );

		$order = json_decode( $data['meta_data'][1]['value'], true );
		self::assertSame( [ 'snapshot_version', 'package_total_delivery_amount', 'destination_zone_id', 'groups' ], array_keys( $order ) );
		self::assertSame( [ [ 'shipping_method_label' => 'Delivery to Accra', 'fulfilment_choice' => 'delivery' ] ], $order['groups'] );

		$line = $data['line_items'][0]['meta_data'][0];
		self::assertSame(
			[
				'fulfilment_choice'           => 'delivery',
				'delivery_offer_public_label' => 'Standard',
				'estimate_text'               => '1 to 2 days',
				'pickup_address'              => null,
				'matching_location'           => [ 'state' => 'AA', 'city' => 'Accra' ],
			],
			json_decode( $line['value'], true )
		);
		self::assertSame( $line['value'], $line['display_value'] );
		self::assertStringNotContainsString( 'PRIVATE', (string) json_encode( $data ) );
	}

	public function test_an_order_shows_its_promised_days_without_internal_ids(): void {
		$stored   = '{"format":1,"groups":{"in_warehouse|delivery|8|PRIVATE":{"format":1,"from":"2027-01-04","to":"2027-01-05","timezone":"Africa/Accra","rule":"PRIVATE"},"in_warehouse|store_pickup|9|PRIVATE":{"from":"2027-01-04","to":"2027-01-04","timezone":"Africa/Accra"},"PRIVATE":{"from":"2027-01-06"},"x|delivery|1":"PRIVATE"},"runtime":"PRIVATE"}';
		$response = new \WP_REST_Response( [ 'meta_data' => [ self::meta( 1, FrozenOrderPromiseReader::META_KEY, $stored ) ] ] );
		( new WooCommerceOrderPrivateFields() )->filter_order( $response );

		self::assertSame(
			'{"format":1,"groups":[{"fulfilment_choice":"delivery","from":"2027-01-04","to":"2027-01-05","timezone":"Africa/Accra"},{"fulfilment_choice":"store_pickup","from":"2027-01-04","to":"2027-01-04","timezone":"Africa/Accra"},{"fulfilment_choice":null,"from":"2027-01-06"}]}',
			$response->get_data()['meta_data'][0]['value']
		);

		$unreadable = new \WP_REST_Response( [ 'meta_data' => [ self::meta( 1, FrozenOrderPromiseReader::META_KEY, 'PRIVATE' ) ] ] );
		( new WooCommerceOrderPrivateFields() )->filter_order( $unreadable );
		self::assertSame( [ 'meta_data' => [] ], $unreadable->get_data() );
	}

	public function test_refunds_and_v4_keep_none_of_our_fields(): void {
		$data = $this->answer( 'filter_without_exceptions' );

		self::assertSame( [ '_other_plugin' ], array_column( $data['meta_data'], 'key' ) );
		self::assertSame( [ 'Size' ], array_column( $data['line_items'][0]['meta_data'], 'key' ) );
	}

	public function test_an_unreadable_record_is_left_out_whole(): void {
		foreach ( [ '{"delivery_address":"PRIVATE', 'PRIVATE', null, [ 'x' => 'PRIVATE' ] ] as $value ) {
			$response = new \WP_REST_Response( [ 'meta_data' => [ self::meta( 1, self::ORDER_RECORD, $value ) ] ] );
			( new WooCommerceOrderPrivateFields() )->filter_order( $response );
			self::assertSame( [ 'meta_data' => [] ], $response->get_data() );
		}
	}

	public function test_every_registered_key_is_either_known_here_or_left_out(): void {
		$rows     = array_map( static fn ( string $key ): object => self::meta( 1, $key, 'x' ), [ ...DataLifecycleManifest::WOO_META_KEYS, '_cetech_de_added_next_year' ] );
		$response = new \WP_REST_Response( [ 'meta_data' => $rows ] );
		( new WooCommerceOrderPrivateFields() )->filter_order( $response );

		self::assertSame(
			[ '_cetech_de_delivery_snapshot_version', '_cetech_de_order_delivery_snapshot_version', '_cetech_de_shipment_creation_state', '_cetech_de_shipment_creation_error_code', '_cetech_de_shipment_creation_attempted_at', '_cetech_de_cod_awaiting_shipment', '_cetech_de_part_delivery', '_cetech_de_part_import_duty', '_cetech_de_part_customs_fee' ],
			array_map( static fn ( object $row ): string => $row->get_data()['key'], $response->get_data()['meta_data'] )
		);
	}

	public function test_sending_an_order_back_does_not_replace_the_stored_records(): void {
		$record = self::meta( 5, self::LINE_RECORD, '{"rate_card_id":3}' );
		$other  = self::meta( 6, '_other_plugin', 'a' );
		$record->value = '{"shortened":true}';
		$record->key   = 'renamed';
		$other->value  = 'b';
		$item          = new class( [ $record, $other ] ) {
			/** @param list<object> $meta */
			public function __construct( private array $meta ) {}
			/** @return list<object> */
			public function get_meta_data(): array { return $this->meta; }
		};

		self::assertSame( $item, ( new WooCommerceOrderPrivateFields() )->keep_stored_records( $item ) );
		self::assertSame( [], $record->get_changes() );
		self::assertSame( [ 'value' => 'b' ], $other->get_changes() );
	}

	public function test_answers_it_does_not_know_are_left_alone(): void {
		$fields = new WooCommerceOrderPrivateFields();
		self::assertSame( 'text', $fields->filter_order( 'text' ) );
		$response = new \WP_REST_Response( [ 'id' => 1, 'line_items' => null ] );
		self::assertSame( [ 'id' => 1, 'line_items' => null ], $fields->filter_order( $response )->get_data() );
		self::assertNull( $fields->keep_stored_records( null ) );
	}

	/** @return array<string, mixed> */
	private function answer( string $method ): array {
		$order = json_encode(
			[
				'snapshot_version'              => '2',
				'package_total_delivery_amount' => '30.0000',
				'destination_zone_id'           => 4,
				'delivery_quote'                => [ 'quote_id' => 'PRIVATE' ],
				'groups'                        => [ [ 'group_id' => 'PRIVATE', 'shipping_method_label' => 'Delivery to Accra', 'fulfilment_choice' => 'delivery' ] ],
			]
		);
		$line = json_encode(
			[
				'fulfilment_choice'           => 'delivery',
				'delivery_offer_public_label' => 'Standard',
				'estimate_text'               => '1 to 2 days',
				'rate_card_code'              => 'PRIVATE',
				'delivery_group_id'           => 'PRIVATE',
				'pickup_address'              => null,
				'matching_location'           => [ 'state' => 'AA', 'city' => 'Accra', 'postcode' => 'PRIVATE' ],
				'delivery_address'            => [ 'phone' => 'PRIVATE' ],
			]
		);
		$response = new \WP_REST_Response(
			[
				'id'             => 1,
				'meta_data'      => [
					self::meta( 1, '_other_plugin', 'a' ),
					self::meta( 2, self::ORDER_RECORD, $order ),
					self::meta( 3, '_cetech_de_order_delivery_snapshot_version', '2' ),
					self::meta( 4, '_cetech_de_promise_snapshot', 'PRIVATE' ),
					self::meta( 5, '_cetech_de_shipment_creation_state', 'succeeded' ),
					self::meta( 6, '_cetech_de_cod_awaiting_shipment', 'awaiting' ),
				],
				'line_items'     => [
					[
						'id'        => 9,
						'meta_data' => [
							[ 'id' => 1, 'key' => self::LINE_RECORD, 'value' => $line, 'display_key' => self::LINE_RECORD, 'display_value' => $line ],
							[ 'id' => 2, 'key' => '_cetech_de_cart_item_key', 'value' => 'PRIVATE', 'display_key' => 'x', 'display_value' => 'PRIVATE' ],
							[ 'id' => 3, 'key' => 'Size', 'value' => 'L', 'display_key' => 'Size', 'display_value' => 'L' ],
						],
					],
				],
				'shipping_lines' => [ [ 'id' => 10, 'meta_data' => [ [ 'id' => 1, 'key' => 'cetech_de_group_id', 'value' => 'PRIVATE' ] ] ] ],
			]
		);
		$answer = ( new WooCommerceOrderPrivateFields() )->{$method}( $response );
		self::assertSame( $response, $answer );

		// As a client receives it.
		return json_decode( (string) json_encode( $response->get_data() ), true );
	}

	/** Behaves like WooCommerce's WC_Meta_Data: a change stays apart from the stored value until saved. */
	private static function meta( int $id, string $key, mixed $value ): object {
		return new class( [ 'id' => $id, 'key' => $key, 'value' => $value ] ) implements \JsonSerializable {
			/** @var array<string, mixed> */
			private array $current;

			/** @param array<string, mixed> $stored */
			public function __construct( private array $stored ) {
				$this->current = $stored;
			}

			public function __set( string $name, mixed $value ): void {
				$this->current[ $name ] = $value;
			}

			/** @return array<string, mixed> */
			public function get_data(): array {
				return $this->stored;
			}

			/** @return array<string, mixed> */
			public function jsonSerialize(): array {
				return $this->stored;
			}

			/** @return array<string, mixed> */
			public function get_changes(): array {
				return array_filter( $this->current, fn ( mixed $value, string $name ): bool => $value !== $this->stored[ $name ], ARRAY_FILTER_USE_BOTH );
			}
		};
	}
}
