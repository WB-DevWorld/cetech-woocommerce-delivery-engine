<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliveryFix;
use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliverySetupReadModel;
use CetechDeliveryEngine\Application\Api\OrderDelivery\OrderDeliveryBlockReader;
use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Application\CustomerContext\CustomerFacingDeliveryPrice;
use CetechDeliveryEngine\Application\ProductFees\ProductFeesImport;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\ProductFees\CountryFees;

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
		'DeliverySetup',
		'ProductDelivery',
		'ProductFees',
		'ProductFeesResult',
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
			'DeliverySetup'      => self::delivery_setup(),
			'ProductDelivery'    => self::product_delivery(),
			'ProductFees'        => self::product_fees(),
			'ProductFeesResult'  => self::product_fees_result(),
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
				'collect_by'        => [
					'type'        => [ 'string', 'null' ],
					'format'      => 'date',
					'description' => 'The last day the store keeps a pickup, in the shop\'s time zone, as the customer reads it. Only while the status is `ready_for_collection`, otherwise null. Not in the GET /shipments list.',
				],
				'next_steps'        => [
					'type'        => 'array',
					'description' => 'The statuses that staff or `POST /shipments/{id}/status` can record next. Empty when it is finished. Not in the GET /shipments list.',
					'items'       => [
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => [ 'status', 'status_label', 'needs_reason' ],
						'properties'           => [
							'status'       => self::status(),
							'status_label' => [ 'type' => 'string' ],
							'needs_reason' => [ 'type' => 'boolean', 'description' => 'The change is refused without a `reason`.' ],
						],
					],
				],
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
	public static function delivery_setup(): array {
		$text = static fn ( string $description ): array => [ 'type' => [ 'string', 'null' ], 'description' => $description ];

		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'state', 'ready', 'reason', 'fix', 'default_setup', 'setups', 'place', 'choices', 'delivery_areas' ],
			'properties'           => [
				'state'          => [ 'type' => 'string', 'enum' => DeliverySetupReadModel::SHOP_STATES ],
				'ready'          => [ 'type' => 'boolean', 'description' => 'True when a new product without settings of its own gets a delivery or pickup choice. It speaks of the settings, not of one place.' ],
				'reason'         => $text( 'For people: what is missing, in the shop or at the place that was asked about.' ),
				'fix'            => self::delivery_fix(),
				'default_setup'  => $text( 'Key of the setup that such a product gets.' ),
				'setups'         => [
					'type'  => 'array',
					'items' => [
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => [ 'key', 'revision', 'label', 'is_default', 'configured', 'delivery_method', 'delivery_options', 'estimated_delivery' ],
						'properties'           => [
							'key'                => [ 'type' => 'string' ],
							'revision'           => $text( 'Changes when the setup, one of its Delivery Options or its pickup location changes. Not when a price or a Delivery Area changes. Compare it, and read nothing from it. Null while the setup was never saved.' ),
							'label'              => [ 'type' => 'string' ],
							'is_default'         => [ 'type' => 'boolean' ],
							'configured'         => [ 'type' => 'boolean', 'description' => 'It has a Delivery Option or a pickup location.' ],
							'delivery_method'    => $text( 'For people: delivery, pickup or both.' ),
							'delivery_options'   => $text( 'For people: the names of its Delivery Options.' ),
							'estimated_delivery' => $text( 'For people.' ),
						],
					],
				],
				'place'          => [ 'type' => [ 'string', 'null' ], 'enum' => [ ...DeliverySetupReadModel::PLACE_STATES, null ], 'description' => 'What the default setup does at the asked place. Null when no place was given, or the shop is not ready. For a country alone, `served` means at least a part of it. `pickup_only`: customers can only collect. `incomplete`: give the region and the town.' ],
				'choices'        => [
					'type'        => 'array',
					'description' => 'What the default setup offers, at the asked place or everywhere. Only what is switched on. A product with settings of its own can differ.',
					'items'       => [
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => [ 'fulfilment_choice', 'delivery_option_id', 'label', 'description', 'estimate', 'delivery_areas' ],
						'properties'           => [
							'fulfilment_choice'  => [ 'type' => 'string', 'enum' => [ 'delivery', 'store_pickup' ] ],
							'delivery_option_id' => [ 'type' => [ 'integer', 'null' ], 'description' => 'Null for pickup.' ],
							'label'              => $text( 'The name customers see. For pickup: the name of the pickup location.' ),
							'description'        => $text( 'For pickup: its public address.' ),
							'estimate'           => $text( 'For people, not a date.' ),
							'delivery_areas'     => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Codes of the Delivery Areas with a price for it. Empty for pickup, for a fee agreed after the order, and when a region or town was asked.' ],
						],
					],
				],
				'delivery_areas' => [
					'type'        => 'array',
					'description' => 'The active Delivery Areas.',
					'items'       => [
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => [ 'code', 'name', 'countries' ],
						'properties'           => [
							'code'      => [ 'type' => 'string', 'description' => 'As `delivery_area.code` on an order.' ],
							'name'      => [ 'type' => 'string' ],
							'countries' => [ 'type' => [ 'array', 'null' ], 'items' => [ 'type' => 'string' ], 'description' => 'Two-letter codes of the countries it lies in. Null when it is not limited to a country, empty when it reaches nobody.' ],
						],
					],
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function delivery_fix(): array {
		return [
			'type'                 => [ 'object', 'null' ],
			'description'          => 'Where staff put it right. Null when nothing is missing.',
			'additionalProperties' => false,
			'required'             => [ 'task', 'label', 'who', 'url' ],
			'properties'           => [
				'task'  => [ 'type' => 'string', 'enum' => array_column( DeliveryFix::cases(), 'value' ) ],
				'label' => [ 'type' => 'string', 'description' => 'For a button, in the language of the shop.' ],
				'who'   => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'The WordPress roles that may do it, by the name people see.' ],
				'url'   => [ 'type' => 'string', 'description' => 'The page in WordPress. It asks a person to sign in when needed. With `return_url` it has a button back to your system.' ],
			],
		];
	}

	/** @return array<string, mixed> */
	public static function product_fees(): array {
		$amount = [ 'type' => 'string', 'pattern' => '^\\d{1,8}\\.\\d{2}$' ];

		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'sku', 'product_id', 'currency', 'countries' ],
			'properties'           => [
				'sku'        => [ 'type' => 'string' ],
				'product_id' => [ 'type' => 'integer', 'description' => 'The product or variation in this shop.' ],
				'currency'   => [ 'type' => [ 'string', 'null' ], 'description' => 'Null when no fees are stored.' ],
				'countries'  => [
					'type'                 => 'object',
					'description'          => 'Only what is stored on this SKU itself. A variation takes a country that is missing here from its product.',
					'additionalProperties' => [
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => [ CountryFees::DELIVERY, CountryFees::IMPORT_DUTY, CountryFees::CUSTOMS_FEE ],
						'properties'           => [
							CountryFees::DELIVERY      => $amount,
							CountryFees::IMPORT_DUTY   => $amount,
							CountryFees::CUSTOMS_FEE   => $amount,
							CountryFees::FURTHER_PIECE => $amount,
						],
					],
				],
			],
		];
	}

	/** @return array<string, mixed> */
	public static function product_fees_result(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'dry_run', 'products' ],
			'properties'           => [
				'dry_run'  => [ 'type' => 'boolean' ],
				'products' => [
					'type'        => 'array',
					'description' => 'One answer for each product, in the order they were sent. A refused one keeps what it had.',
					'items'       => [
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => [ 'sku', 'product_id', 'state', 'reason', 'field' ],
						'properties'           => [
							'sku'        => [ 'type' => 'string' ],
							'product_id' => [ 'type' => [ 'integer', 'null' ] ],
							'state'      => [ 'type' => 'string', 'enum' => ProductFeesImport::STATES ],
							'reason'     => [ 'type' => [ 'string', 'null' ], 'enum' => [ ...ProductFeesImport::REASONS, null ] ],
							'field'      => [ 'type' => [ 'string', 'null' ], 'description' => 'With `invalid_fees`: the first wrong field, such as `US.import_duty`.' ],
						],
					],
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function product_delivery(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'product_id', 'variation_id', 'state', 'ready', 'reason', 'fix', 'settings_from', 'setup', 'place', 'choices', 'variations_not_ready' ],
			'properties'           => [
				'product_id'           => [ 'type' => 'integer' ],
				'variation_id'         => [ 'type' => [ 'integer', 'null' ] ],
				'state'                => [ 'type' => 'string', 'enum' => DeliverySetupReadModel::PRODUCT_STATES ],
				'ready'                => [ 'type' => 'boolean', 'description' => 'True for `ready` and `nothing_to_deliver`. It speaks of the settings, not of one place.' ],
				'reason'               => [ 'type' => [ 'string', 'null' ], 'description' => 'For people: what is still missing, for the product or at the asked place.' ],
				'fix'                  => self::delivery_fix(),
				'settings_from'        => [ 'type' => [ 'string', 'null' ], 'enum' => [ ...DeliverySetupReadModel::SETTINGS_FROM, null ], 'description' => '`shop` is the default setup. `product` and `variation` have settings of their own. For all variations together: `variation` when at least one has its own. Null for a variable product without variations.' ],
				'setup'                => [ 'type' => [ 'string', 'null' ], 'description' => 'Key of the setup that applies, as in `GET /delivery-setup`. Null with older rules, and for all variations together.' ],
				'place'                => [ 'type' => [ 'string', 'null' ], 'enum' => [ ...DeliverySetupReadModel::PLACE_STATES, null ], 'description' => 'Null when no place was given, or the product is not ready. `served`: delivery is possible. `pickup_only`: it can only be collected. `incomplete`: a town or region is needed.' ],
				'choices'              => [
					'type'        => 'array',
					'description' => 'With a place: what a shopper there can choose. Without one: every choice of the product, delivery without a price.',
					'items'       => [
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => [ 'fulfilment_choice', 'delivery_option_id', 'label', 'description', 'estimate', 'price', 'is_available', 'is_default' ],
						'properties'           => [
							'fulfilment_choice'  => [ 'type' => 'string', 'enum' => [ 'delivery', 'store_pickup' ] ],
							'delivery_option_id' => [ 'type' => [ 'integer', 'null' ], 'description' => 'As in `GET /delivery-options`. Null for pickup.' ],
							'label'              => [ 'type' => [ 'string', 'null' ] ],
							'description'        => [ 'type' => [ 'string', 'null' ] ],
							'estimate'           => [ 'type' => [ 'string', 'null' ], 'description' => 'The delivery time as shoppers read it.' ],
							'price'              => [
								'type'                 => [ 'object', 'null' ],
								'additionalProperties' => false,
								'required'             => [ 'amount', 'currency', 'basis', 'text' ],
								'properties'           => [
									'amount'   => [ 'type' => [ 'string', 'null' ], 'description' => 'For the asked quantity. Null when the fee is agreed after the order.' ],
									'currency' => [ 'type' => 'string' ],
									'basis'    => [ 'type' => 'string', 'enum' => [ CustomerFacingDeliveryPrice::BASIS_FREE, CustomerFacingDeliveryPrice::BASIS_AFTER_ORDER, CustomerFacingDeliveryPrice::BASIS_PER_ITEM, CustomerFacingDeliveryPrice::BASIS_PER_SHIPMENT ] ],
									'text'     => [ 'type' => [ 'string', 'null' ], 'description' => 'As shoppers read it, with a minimum order where there is one.' ],
								],
							],
							'is_available'       => [ 'type' => 'boolean' ],
							'is_default'         => [ 'type' => 'boolean' ],
						],
					],
				],
				'variations_not_ready' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => 'Only for a variable product asked without `variation_id`.' ],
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
