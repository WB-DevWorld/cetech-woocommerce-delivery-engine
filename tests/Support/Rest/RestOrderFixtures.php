<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

use CetechDeliveryEngine\Application\Order\OrderDeliveryGroupSnapshot;
use CetechDeliveryEngine\Application\Order\OrderDeliveryLineSnapshot;
use CetechDeliveryEngine\Application\Order\OrderDeliveryPackageSnapshot;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionIntent;
use CetechDeliveryEngine\Application\Shipping\DeliveryGroupIdentity;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Tests\Unit\CustomerContext\PerItemContextFixtures;

/**
 * A realistic multi-group order for the REST block: two delivery groups to the same town (same
 * line title, different supplier and origin in the internal group id) and one store pickup. Every
 * private fact a real order carries is present, so the privacy test can prove none leaks.
 */
final class RestOrderFixtures {

	public const ORDER_ID = 50386;

	public const PICKUP_NAME = 'Osu Showroom';

	public const PICKUP_ADDRESS = 'Oxford Street, Osu, Accra';

	public const PRIVATE_RATE_CARD_CODE = 'PRIVATE-RATE-CARD-CODE';

	public const PRIVATE_NOTE = 'PRIVATE STAFF NOTE';

	public const PUBLIC_NOTE = 'PUBLIC NOTE NOT PUBLISHED';

	public const INTERNAL_COST = '12.3456';

	public const INTERNAL_ROUTE = 'private-route-air';

	/**
	 * The Delivery Area the fixture lines are frozen to (zone id 4).
	 *
	 * @return array<string, mixed>
	 */
	public static function area(): array {
		return [ 'id' => 4, 'internal_code' => 'accra-east', 'internal_name' => 'Accra East (staff)', 'public_label' => 'Accra East', 'status' => 'active' ];
	}

	public static function context(): CustomerCartContext {
		return PerItemContextFixtures::deliveryContext( 10, PerItemContextFixtures::deliveryEastLegon() );
	}

	/** Offer 10, logistics profile 3, supplier 5, origin 7, to the customer's East Legon address. */
	public static function first_group_id(): string {
		return (string) DeliveryGroupIdentity::forHistorical(
			[ 'fulfilment_availability' => 'in_warehouse', 'fulfilment_choice' => 'delivery', 'delivery_offer_id' => 10, 'logistics_profile_id' => 3, 'supplier_id' => 5, 'origin_id' => 7 ],
			self::context()
		);
	}

	/** Offer 10 again, but supplier 6 and origin 8: a second charge to the same town. */
	public static function second_group_id(): string {
		return (string) DeliveryGroupIdentity::forHistorical(
			[ 'fulfilment_availability' => 'in_warehouse', 'fulfilment_choice' => 'delivery', 'delivery_offer_id' => 10, 'logistics_profile_id' => 3, 'supplier_id' => 6, 'origin_id' => 8 ],
			self::context()
		);
	}

	public static function pickup_group_id(): string {
		return (string) DeliveryGroupIdentity::forHistorical(
			[ 'fulfilment_availability' => 'in_store', 'fulfilment_choice' => 'store_pickup' ],
			CustomerCartContext::pickup( 12 )
		);
	}

	/**
	 * @param bool   $with_package   Whether the order-level package snapshot is present.
	 * @param string $payment_method The WooCommerce gateway id; `cod` is pay on delivery.
	 */
	public static function order( bool $with_package = true, int $order_id = self::ORDER_ID, string $payment_method = '', string $status = 'processing' ): RestTestOrder {
		$items = [
			self::product_item( 701, self::delivery_line( self::first_group_id(), 'Standard Delivery' ) ),
			self::product_item( 702, self::delivery_line( self::second_group_id(), 'Standard Delivery' ) ),
			self::product_item( 703, self::pickup_line( self::pickup_group_id() ) ),
		];
		$shipping = [
			new RestTestShippingItem( 901, 'Delivery to East Legon', '25', '3.75', meta: [ 'cetech_de_group_id' => self::first_group_id() ] ),
			new RestTestShippingItem( 902, 'Delivery to East Legon', '18.5', '0', meta: [ 'cetech_de_group_id' => self::second_group_id() ] ),
			new RestTestShippingItem( 903, 'Store Pickup', '0', '0', meta: [ 'cetech_de_group_id' => self::pickup_group_id() ] ),
			new RestTestShippingItem( 904, 'Flat rate', '5', '0', 'flat_rate' ),
		];
		$meta = [];
		if ( $with_package ) {
			$package = new OrderDeliveryPackageSnapshot(
				OrderDeliverySnapshot::VERSION,
				'delivery_engine_selected_offer',
				'Delivery',
				'43.50',
				'GHS',
				4,
				OrderDeliverySnapshot::PACKAGE_STATUS_SUCCESS,
				'2026-11-20 10:00:00',
				[
					new OrderDeliveryGroupSnapshot( self::first_group_id(), 'delivery_engine_selected_offer', 'Delivery to East Legon', '25.00', 'delivery', false, 0 ),
					new OrderDeliveryGroupSnapshot( self::second_group_id(), 'delivery_engine_selected_offer', 'Delivery to East Legon', '18.50', 'delivery', false, 1 ),
					new OrderDeliveryGroupSnapshot( self::pickup_group_id(), 'delivery_engine_selected_offer', 'Store Pickup', '0.00', 'store_pickup', true, 2 ),
				]
			);
			$meta[ OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT ]    = (string) wp_json_encode( $package->toArray() );
			$meta[ OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION ] = OrderDeliverySnapshot::VERSION;
		}

		return new RestTestOrder(
			[
				'id'             => $order_id,
				'order_number'   => (string) $order_id,
				'status'         => $status,
				'paid'           => true,
				'payment_method' => $payment_method,
				'items'          => $items,
				'shipping_items' => $shipping,
				'meta'           => $meta,
				'shipping_address' => '12 Boundary Rd, House 4, East Legon',
			]
		);
	}

	/**
	 * Shipments for both delivery groups, with every private column filled.
	 *
	 * @return array{0: Shipment, 1: Shipment}
	 */
	public static function store_shipments( ShipmentRepositoryInterface $repository, int $order_id = self::ORDER_ID ): array {
		$first = $repository->create( self::shipment( $order_id, self::first_group_id(), ShipmentStatus::Dispatched, 1 ) );
		$repository->replaceItems( $first->id, [ ShipmentItem::create( $first->id, $order_id, 701, 2, 1601, null, 'Kente cloth' ) ] );
		$second = $repository->create( self::shipment( $order_id, self::second_group_id(), ShipmentStatus::AwaitingFulfilment, 2 ) );

		return [ $first, $second ];
	}

	public static function shipment( int $order_id, string $group_id, ShipmentStatus $status, int $n ): Shipment {
		return Shipment::create(
			$order_id,
			$group_id,
			$status,
			'in_warehouse',
			'delivery',
			delivery_offer_id: 10,
			delivery_offer_public_label: 'Standard Delivery',
			route: self::INTERNAL_ROUTE,
			service_level: 'private-service-level',
			carrier_visibility: 'assigned_by_store',
			public_carrier_name: 'Private Carrier Name',
			destination_zone_id: 4,
			logistics_profile_id: 3,
			supplier_id: 5,
			origin_id: 7,
			currency_code: 'GHS',
			customer_paid_shipping_amount: '25.00',
			rate_card_id: 9,
			rate_card_code: self::PRIVATE_RATE_CARD_CODE,
			internal_cost: self::INTERNAL_COST,
			eta_original: '3-5 business days',
			eta_current: '4-6 business days',
			tracking_number: 'TRK-' . $n,
			tracking_url: 'https://tracking.example.test/TRK-' . $n,
			tracking_carrier_display: 'Accra Couriers',
			dispatch_at: ShipmentStatus::Dispatched === $status ? '2026-11-21 08:00:00' : null,
			public_note: self::PUBLIC_NOTE,
			private_note: self::PRIVATE_NOTE,
			shipment_number: $order_id . '-D' . $n
		);
	}

	/**
	 * Values that must never appear in a public payload.
	 *
	 * @return list<string>
	 */
	public static function private_values(): array {
		$context = self::context();

		return [
			self::first_group_id(),
			self::second_group_id(),
			self::pickup_group_id(),
			'10-l3-s5-o7',
			'10-l3-s6-o8',
			'|delivery|',
			'12 Boundary Rd',
			'House 4',
			'Mensah',
			'0244000000',
			'GA-000',
			'CETECH',
			(string) $context->delivery_location_identity,
			(string) $context->matching_identity,
			self::PRIVATE_RATE_CARD_CODE,
			self::PRIVATE_NOTE,
			self::PUBLIC_NOTE,
			self::INTERNAL_COST,
			self::INTERNAL_ROUTE,
			'private-service-level',
			'Private Carrier Name',
		];
	}

	public static function delivery_line( string $group_id, string $label ): OrderDeliveryLineSnapshot {
		$context = self::context();

		return new OrderDeliveryLineSnapshot(
			ProductDeliverySelectionIntent::CONTRACT_VERSION,
			OrderDeliverySnapshot::VERSION_V2,
			1601,
			null,
			'in_warehouse',
			'delivery',
			10,
			$label,
			'Delivered by our team',
			'3-5 business days',
			77,
			4,
			2,
			'GHS',
			'25.0000',
			OrderDeliverySnapshot::QUOTE_STATUS_QUOTED,
			9,
			self::PRIVATE_RATE_CARD_CODE,
			'2026-11-20T10:00:00+00:00',
			$group_id,
			null,
			null,
			null,
			$context->contract_version,
			$context->matching_location?->toArray(),
			$context->delivery_address?->toArray(),
			$context->matching_identity,
			$context->delivery_location_identity,
			null
		);
	}

	private static function pickup_line( string $group_id ): OrderDeliveryLineSnapshot {
		$context = CustomerCartContext::pickup( 12 );

		return new OrderDeliveryLineSnapshot(
			ProductDeliverySelectionIntent::CONTRACT_VERSION,
			OrderDeliverySnapshot::VERSION_V2,
			1603,
			null,
			'in_store',
			'store_pickup',
			null,
			'Store pickup',
			null,
			null,
			null,
			null,
			1,
			'GHS',
			null,
			OrderDeliverySnapshot::QUOTE_STATUS_SELECTION_ONLY,
			null,
			null,
			'2026-11-20T10:00:00+00:00',
			$group_id,
			self::PICKUP_NAME,
			self::PICKUP_ADDRESS,
			'Bring the order number',
			$context->contract_version,
			null,
			null,
			null,
			null,
			12
		);
	}

	public static function product_item( int $id, OrderDeliveryLineSnapshot $snapshot ): \WC_Order_Item_Product {
		return new \WC_Order_Item_Product(
			[
				'id'   => $id,
				'name' => 'Product ' . $id,
				'meta' => [
					OrderDeliverySnapshot::META_LINE_SNAPSHOT         => (string) wp_json_encode( $snapshot->toArray() ),
					OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION => $snapshot->snapshot_version,
				],
			]
		);
	}
}
