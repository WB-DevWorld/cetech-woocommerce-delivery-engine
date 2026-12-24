<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

use CetechDeliveryEngine\Application\Api\OrderDelivery\OrderDeliveryBlockReader;
use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

/**
 * JSON Schemas of the `cetech-de/v1` payloads (DE-API-004), shared by the route schemas and the
 * OpenAPI document (docs/api/cetech-de-v1.openapi.json, checked by a test).
 *
 * Each method returns the schema with nested component schemas inline; given `$ref`, a nested
 * component is returned as a reference instead, which is how the OpenAPI document names them.
 * Descriptions are developer documentation, not customer text.
 */
final class RestSchemas {

	public const DRAFT = 'http://json-schema.org/draft-04/schema#';

	/** Component names in the OpenAPI document. */
	public const COMPONENTS = [
		'DeliveryBlock',
		'DeliveryGroup',
		'ShipmentReference',
		'Shipment',
		'ShipmentItem',
		'ShipmentList',
		'OrderShipments',
		'DeliveryOption',
		'DeliveryOptionList',
		'Error',
	];

	private function __construct() {
	}

	/**
	 * @param (\Closure(string): array<string, mixed>)|null $ref
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function components( ?\Closure $ref = null ): array {
		return [
			'DeliveryBlock'      => self::delivery_block( $ref ),
			'DeliveryGroup'      => self::delivery_group( $ref ),
			'ShipmentReference'  => self::shipment_reference(),
			'Shipment'           => self::shipment( $ref ),
			'ShipmentItem'       => self::shipment_item(),
			'ShipmentList'       => self::shipment_list( $ref ),
			'OrderShipments'     => self::order_shipments( $ref ),
			'DeliveryOption'     => self::delivery_option(),
			'DeliveryOptionList' => self::delivery_option_list( $ref ),
			'Error'              => self::error(),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function delivery_block( ?\Closure $ref = null ): array {
		return [
			'type'                 => 'object',
			'description'          => 'The delivery block of one order: one entry per delivery group. Built from the order\'s own shipping lines and frozen snapshots; never recalculated.',
			'additionalProperties' => false,
			'required'             => [ 'version', 'order_id', 'currency', 'groups' ],
			'properties'           => [
				'version'  => [
					'type'        => 'integer',
					'enum'        => [ OrderDeliveryBlockReader::VERSION ],
					'description' => 'Block format. A change that removes or renames a field raises it.',
				],
				'order_id' => [ 'type' => 'integer', 'description' => 'The WooCommerce order id.' ],
				'currency' => [ 'type' => 'string', 'description' => 'The order currency (ISO 4217), as charged. No conversion.' ],
				'groups'   => [
					'type'  => 'array',
					'items' => self::nested( 'DeliveryGroup', self::delivery_group( $ref ), $ref ),
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function delivery_group( ?\Closure $ref = null ): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'group_ref', 'shipping_line_id', 'fulfilment_choice', 'label', 'delivery_option', 'amount', 'tax', 'currency', 'pickup_location', 'delivery_area', 'place', 'promised_window', 'shipments' ],
			'properties'           => [
				'group_ref'         => [
					'type'        => 'string',
					'pattern'     => '^' . PublicGroupReference::PREFIX . '[a-f0-9]{' . PublicGroupReference::LENGTH . '}$',
					'description' => 'Opaque reference of the group within this order; not the internal group id. Stable only while the site authentication salts are unchanged: rotating them changes every group_ref. Key on shipping_line_id first.',
				],
				'shipping_line_id'  => [ 'type' => [ 'integer', 'null' ], 'description' => 'The WooCommerce shipping line that charged this group; null when the order has no line for it.' ],
				'fulfilment_choice' => [ 'type' => [ 'string', 'null' ], 'enum' => [ 'delivery', 'store_pickup', null ] ],
				'label'             => [ 'type' => [ 'string', 'null' ], 'description' => 'The public label the customer saw, for example the shipping line title.' ],
				'delivery_option'   => [ 'type' => [ 'string', 'null' ], 'description' => 'The public Delivery Option label frozen on the order.' ],
				'amount'            => [ 'type' => [ 'string', 'null' ], 'description' => 'Customer-paid amount of the shipping line, excluding tax, as a decimal string.' ],
				'tax'               => [ 'type' => [ 'string', 'null' ], 'description' => 'Tax on the shipping line, as a decimal string.' ],
				'currency'          => [ 'type' => 'string' ],
				'pickup_location'   => [
					'type'                 => [ 'object', 'null' ],
					'description'          => 'For store pickup: the pickup location\'s public name and public address. Never a customer address.',
					'additionalProperties' => false,
					'required'             => [ 'name', 'address' ],
					'properties'           => [
						'name'    => [ 'type' => [ 'string', 'null' ] ],
						'address' => [ 'type' => [ 'string', 'null' ] ],
					],
				],
				'delivery_area'     => [
					'type'                 => [ 'object', 'null' ],
					'description'          => 'The Delivery Area the group was priced for. Null for pickup, and when the area was deleted or not recorded.',
					'additionalProperties' => false,
					'required'             => [ 'code', 'name' ],
					'properties'           => [
						'code' => [ 'type' => 'string', 'description' => 'The area code set by staff. Key on this.' ],
						'name' => [ 'type' => [ 'string', 'null' ], 'description' => 'The area name today: its public label, or its staff name when it has none.' ],
					],
				],
				'place'             => [
					'type'                 => [ 'object', 'null' ],
					'description'          => 'The town the group is delivered to, as the customer chose it. Name only: never a street, postcode or recipient. Null for pickup, and when no town was chosen.',
					'additionalProperties' => false,
					'required'             => [ 'name' ],
					'properties'           => [
						'name' => [ 'type' => 'string' ],
					],
				],
				'promised_window'   => [
					'type'                 => [ 'object', 'null' ],
					'description'          => 'The promised delivery window frozen when the order was placed, as calendar dates in a named time zone.',
					'additionalProperties' => false,
					'required'             => [ 'from', 'to', 'timezone' ],
					'properties'           => [
						'from'     => [ 'type' => 'string', 'format' => 'date' ],
						'to'       => [ 'type' => 'string', 'format' => 'date' ],
						'timezone' => [ 'type' => 'string' ],
					],
				],
				'shipments'         => [
					'type'  => 'array',
					'items' => self::nested( 'ShipmentReference', self::shipment_reference(), $ref ),
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function shipment_reference(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'id', 'shipment_number', 'status', 'status_label' ],
			'properties'           => [
				'id'              => [ 'type' => 'integer' ],
				'shipment_number' => [ 'type' => 'string' ],
				'status'          => self::status(),
				'status_label'    => [ 'type' => 'string', 'description' => 'Translated status label. Compare `status`, not this.' ],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function shipment( ?\Closure $ref = null ): array {
		$nullable_text = [ 'type' => [ 'string', 'null' ] ];
		$nullable_time = [ 'type' => [ 'string', 'null' ], 'format' => 'date-time' ];

		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'id', 'shipment_number', 'order_id', 'group_ref', 'fulfilment_choice', 'status', 'status_label', 'delivery_option', 'carrier', 'tracking_number', 'tracking_url', 'estimate_text', 'dispatched_at', 'delivered_at', 'created_at', 'updated_at' ],
			'properties'           => [
				'id'                => [ 'type' => 'integer' ],
				'shipment_number'   => [ 'type' => 'string' ],
				'order_id'          => [ 'type' => 'integer' ],
				'group_ref'         => [
					'type'        => 'string',
					'pattern'     => '^' . PublicGroupReference::PREFIX . '[a-f0-9]{' . PublicGroupReference::LENGTH . '}$',
					'description' => 'Joins the shipment to its group in the order delivery block. Changes if the site authentication salts are rotated.',
				],
				'fulfilment_choice' => [ 'type' => [ 'string', 'null' ], 'enum' => [ 'delivery', 'store_pickup', null ] ],
				'status'            => self::status(),
				'status_label'      => [ 'type' => 'string' ],
				'delivery_option'   => $nullable_text,
				'carrier'           => $nullable_text,
				'tracking_number'   => $nullable_text,
				'tracking_url'      => [ 'type' => [ 'string', 'null' ], 'format' => 'uri' ],
				'estimate_text'     => $nullable_text,
				'dispatched_at'     => $nullable_time,
				'delivered_at'      => array_merge( $nullable_time, [ 'description' => 'When the delivery happened. Null until delivered, and for deliveries recorded by versions that did not store it.' ] ),
				'created_at'        => $nullable_time,
				'updated_at'        => array_merge( $nullable_time, [ 'description' => 'UTC, to the second. The changed-since list orders by this, then by id. Re-read with an overlap (for example changed_since two minutes before the last value seen): a row that commits late can carry an earlier time.' ] ),
				'items'             => [
					'type'        => 'array',
					'description' => 'Not in the GET /shipments list.',
					'items'       => self::nested( 'ShipmentItem', self::shipment_item(), $ref ),
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function shipment_item(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'order_item_id', 'product_id', 'variation_id', 'quantity', 'name' ],
			'properties'           => [
				'order_item_id' => [ 'type' => 'integer' ],
				'product_id'    => [ 'type' => [ 'integer', 'null' ] ],
				'variation_id'  => [ 'type' => [ 'integer', 'null' ] ],
				'quantity'      => [ 'type' => 'integer' ],
				'name'          => [ 'type' => [ 'string', 'null' ], 'description' => 'Product name as recorded on the shipment.' ],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function shipment_list( ?\Closure $ref = null ): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'shipments', 'next_cursor' ],
			'properties'           => [
				'shipments'   => [
					'type'  => 'array',
					'items' => self::nested( 'Shipment', self::shipment( $ref ), $ref ),
				],
				'next_cursor' => [ 'type' => [ 'string', 'null' ], 'description' => 'Pass back as `cursor` for the next page; null on the last page.' ],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function order_shipments( ?\Closure $ref = null ): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'order_id', 'outcome', 'shipments' ],
			'properties'           => [
				'order_id'  => [ 'type' => 'integer' ],
				'outcome'   => [
					'type'        => 'string',
					'enum'        => [ 'created', 'already_exists', 'pickup_only' ],
					'description' => 'created: at least one shipment is new. already_exists: every shipment was there before. pickup_only: the order has only store pickup and the shop does not record pickups, so it gets no shipment. Where the shop records them, a pickup is one of the shipments, with fulfilment_choice store_pickup.',
				],
				'shipments' => [
					'type'  => 'array',
					'items' => self::nested( 'Shipment', self::shipment( $ref ), $ref ),
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function delivery_option(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'id', 'label', 'description' ],
			'properties'           => [
				'id'          => [ 'type' => 'integer' ],
				'label'       => [ 'type' => 'string', 'description' => 'Public label.' ],
				'description' => [ 'type' => [ 'string', 'null' ], 'description' => 'Public description.' ],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function delivery_option_list( ?\Closure $ref = null ): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'delivery_options' ],
			'properties'           => [
				'delivery_options' => [
					'type'  => 'array',
					'items' => self::nested( 'DeliveryOption', self::delivery_option(), $ref ),
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function error(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => true,
			'required'             => [ 'code', 'message', 'data' ],
			'properties'           => [
				'code'    => [ 'type' => 'string', 'description' => 'Stable machine code.' ],
				'message' => [ 'type' => 'string', 'description' => 'Translated, human-readable message.' ],
				'data'    => [
					'type'                 => 'object',
					'additionalProperties' => true,
					'required'             => [ 'status', 'request_id' ],
					'properties'           => [
						'status'                  => [ 'type' => 'integer' ],
						'request_id'              => [ 'type' => 'string', 'description' => 'Also in the X-Request-ID response header.' ],
						'retry_after'             => [ 'type' => 'integer', 'description' => 'Seconds; on 429 and while the first request with an Idempotency-Key is still running. Retry-After carries it too.' ],
						'current_status'          => array_merge( self::status(), [ 'description' => 'The shipment status now; on a refused status change.' ] ),
						'current_carrier'         => [ 'type' => [ 'string', 'null' ], 'description' => 'The carrier now; on `cetech_de_rest_tracking_conflict`.' ],
						'current_tracking_number' => [ 'type' => [ 'string', 'null' ], 'description' => 'The tracking number now; on `cetech_de_rest_tracking_conflict`.' ],
						'current_tracking_url'    => [ 'type' => [ 'string', 'null' ], 'description' => 'The tracking link now; on `cetech_de_rest_tracking_conflict`.' ],
						'order_status'            => [ 'type' => 'string', 'description' => 'The WooCommerce order status; when it prevents creating shipments.' ],
					],
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function status(): array {
		return [ 'type' => 'string', 'enum' => ShipmentStatus::values() ];
	}

	/**
	 * @param array<string, mixed> $inline
	 *
	 * @return array<string, mixed>
	 */
	private static function nested( string $component, array $inline, ?\Closure $ref ): array {
		return null === $ref ? $inline : $ref( $component );
	}
}
