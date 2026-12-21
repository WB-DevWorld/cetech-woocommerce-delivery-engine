<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\OrderDelivery\OrderDeliveryBlockReader;
use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentPublicView;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\NullFrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\DeliveryAddress;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestOrder;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestShippingItem;
use CetechDeliveryEngine\Tests\Unit\CustomerContext\PerItemContextFixtures;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationZoneRepository;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;

/**
 * The order delivery block (L7 item 2, Commerce Bridge note §3): one entry per group, the line's
 * own charge, the frozen public facts, the shipments and the frozen promise; no internal id.
 */
final class OrderDeliveryBlockReaderTest extends RestTestCase {

	private ShipmentRepositoryInterface $shipments;

	private InMemoryDestinationZoneRepository $zones;

	protected function setUp(): void {
		parent::setUp();
		$this->shipments = ShipmentCreationFixtures::repository();
		$this->zones     = new InMemoryDestinationZoneRepository();
		$this->zones->save( RestOrderFixtures::area() );
	}

	public function test_one_entry_per_delivery_engine_line_with_the_lines_own_charge(): void {
		RestOrderFixtures::store_shipments( $this->shipments );
		$block = $this->reader()->for_order( RestOrderFixtures::order() );

		self::assertSame( 1, $block['version'] );
		self::assertSame( RestOrderFixtures::ORDER_ID, $block['order_id'] );
		self::assertSame( 'GHS', $block['currency'] );
		self::assertSame( [ 901, 902, 903 ], array_column( $block['groups'], 'shipping_line_id' ), 'The flat_rate line is not a Delivery Engine group.' );
		self::assertSame( [ '25.00', '18.50', '0.00' ], array_column( $block['groups'], 'amount' ) );
		self::assertSame( [ '3.75', '0.00', '0.00' ], array_column( $block['groups'], 'tax' ) );
		self::assertSame( [ 'delivery', 'delivery', 'store_pickup' ], array_column( $block['groups'], 'fulfilment_choice' ) );
		self::assertSame( [ 'Delivery to East Legon', 'Delivery to East Legon', 'Store Pickup' ], array_column( $block['groups'], 'label' ) );
		self::assertSame( [ 'Standard Delivery', 'Standard Delivery', 'Store pickup' ], array_column( $block['groups'], 'delivery_option' ) );
		self::assertSame( [ 'GHS', 'GHS', 'GHS' ], array_column( $block['groups'], 'currency' ) );
	}

	public function test_two_groups_with_the_same_title_keep_separate_opaque_references(): void {
		$block = $this->reader()->for_order( RestOrderFixtures::order() );
		$refs  = array_column( $block['groups'], 'group_ref' );

		self::assertCount( 3, array_unique( $refs ) );
		foreach ( $refs as $ref ) {
			self::assertTrue( PublicGroupReference::is_reference( $ref ), $ref );
		}
		self::assertSame( self::references()->for_group( RestOrderFixtures::ORDER_ID, RestOrderFixtures::first_group_id() ), $refs[0] );
		self::assertSame( $refs, array_column( $this->reader()->for_order( RestOrderFixtures::order() )['groups'], 'group_ref' ), 'Stable across reads.' );
	}

	public function test_group_reference_is_keyed_per_site_and_unlinkable_across_orders(): void {
		$group = RestOrderFixtures::first_group_id();
		$a     = self::references( 'site-a' );

		self::assertNotSame( $a->for_group( 1, $group ), $a->for_group( 2, $group ), 'The same group on two orders must not correlate.' );
		self::assertNotSame( $a->for_group( 1, $group ), self::references( 'site-b' )->for_group( 1, $group ), 'Without the site key the reference cannot be recomputed.' );
		self::assertNotSame( $a->for_group( 1, $group ), $a->for_shipping_line( 1, 1 ) );
		self::assertStringNotContainsString( 's5', $a->for_group( 1, $group ) );
	}

	public function test_group_reference_refuses_a_missing_or_short_site_key(): void {
		$this->expectException( \RuntimeException::class );
		( new PublicGroupReference( static fn (): string => 'short' ) )->for_group( 1, 'in_warehouse|delivery|1' );
	}

	public function test_pickup_group_shows_the_pickup_locations_public_name_and_address_only(): void {
		$groups = $this->reader()->for_order( RestOrderFixtures::order() )['groups'];

		self::assertSame( [ 'name' => RestOrderFixtures::PICKUP_NAME, 'address' => RestOrderFixtures::PICKUP_ADDRESS ], $groups[2]['pickup_location'] );
		self::assertNull( $groups[0]['pickup_location'], 'A delivery group never carries an address.' );
		self::assertNull( $groups[1]['pickup_location'] );
	}

	public function test_shipments_are_attached_to_their_group_by_number_and_status(): void {
		[ $first, $second ] = RestOrderFixtures::store_shipments( $this->shipments );
		$groups             = $this->reader()->for_order( RestOrderFixtures::order() )['groups'];

		self::assertSame( [ [ 'id' => $first->id, 'shipment_number' => '50386-D1', 'status' => 'dispatched', 'status_label' => 'Dispatched' ] ], $groups[0]['shipments'] );
		self::assertSame( [ [ 'id' => $second->id, 'shipment_number' => '50386-D2', 'status' => 'awaiting_fulfilment', 'status_label' => 'Awaiting fulfilment' ] ], $groups[1]['shipments'] );
		self::assertSame( [], $groups[2]['shipments'], 'Pickup groups get no shipment.' );
	}

	public function test_frozen_promised_window_is_shown_without_its_rule_reference(): void {
		$promises = new class() implements FrozenOrderPromiseReader {
			public function for_order( int $order_id ): array {
				return [ RestOrderFixtures::first_group_id() => PromiseDisplay::window( '2026-12-02', '2026-12-04', 'Africa/Accra', 'rule-7.v3' ) ];
			}
		};
		$groups = $this->reader( $promises )->for_order( RestOrderFixtures::order() )['groups'];

		self::assertSame( [ 'from' => '2026-12-02', 'to' => '2026-12-04', 'timezone' => 'Africa/Accra' ], $groups[0]['promised_window'] );
		self::assertNull( $groups[1]['promised_window'] );
		self::assertStringNotContainsString( 'rule-7', (string) wp_json_encode( $groups ) );
	}

	public function test_default_frozen_promise_reader_gives_no_window(): void {
		$groups = $this->reader( new NullFrozenOrderPromiseReader() )->for_order( RestOrderFixtures::order() )['groups'];

		self::assertSame( [ null, null, null ], array_column( $groups, 'promised_window' ) );
	}

	public function test_without_the_package_snapshot_the_choice_still_comes_from_recorded_facts(): void {
		$groups = $this->reader()->for_order( RestOrderFixtures::order( false ) )['groups'];

		self::assertSame( [ 'delivery', 'delivery', 'store_pickup' ], array_column( $groups, 'fulfilment_choice' ) );
	}

	public function test_a_shipment_without_a_shipping_line_is_still_listed_without_a_charge(): void {
		$this->shipments->create( RestOrderFixtures::shipment( RestOrderFixtures::ORDER_ID, 'in_warehouse|delivery|44', ShipmentStatus::Processing, 3 ) );
		$groups = $this->reader()->for_order( RestOrderFixtures::order() )['groups'];
		$last   = $groups[ count( $groups ) - 1 ];

		self::assertCount( 4, $groups );
		self::assertNull( $last['shipping_line_id'] );
		self::assertNull( $last['amount'] );
		self::assertSame( 'delivery', $last['fulfilment_choice'] );
		self::assertSame( '50386-D3', $last['shipments'][0]['shipment_number'] );
	}

	public function test_a_legacy_line_without_a_group_id_gets_a_line_reference(): void {
		$order  = new RestTestOrder( [ 'id' => 77, 'shipping_items' => [ new RestTestShippingItem( 5, 'Delivery', '10', '0' ) ] ] );
		$groups = $this->reader()->for_order( $order )['groups'];

		self::assertSame( self::references()->for_shipping_line( 77, 5 ), $groups[0]['group_ref'] );
		self::assertNull( $groups[0]['fulfilment_choice'] );
		self::assertSame( '10.00', $groups[0]['amount'] );
	}

	public function test_an_order_without_delivery_engine_lines_has_an_empty_stable_block(): void {
		$order = new RestTestOrder( [ 'id' => 78, 'shipping_items' => [ new RestTestShippingItem( 6, 'Flat rate', '5', '0', 'flat_rate' ) ] ], 'USD' );

		self::assertSame( [ 'version' => 1, 'order_id' => 78, 'currency' => 'USD', 'groups' => [] ], $this->reader()->for_order( $order ) );
	}

	public function test_for_order_id_returns_null_for_an_unknown_order_or_a_non_order(): void {
		$orders = [ RestOrderFixtures::ORDER_ID => RestOrderFixtures::order(), 5 => new \stdClass() ];
		$reader = $this->reader( null, static fn ( int $id ): mixed => $orders[ $id ] ?? false );

		self::assertNull( $reader->for_order_id( 404 ) );
		self::assertNull( $reader->for_order_id( 5 ) );
		self::assertNull( $reader->for_order_id( 0 ) );
		self::assertSame( RestOrderFixtures::ORDER_ID, $reader->for_order_id( RestOrderFixtures::ORDER_ID )['order_id'] ?? null );
	}

	public function test_delivery_groups_carry_the_area_code_and_name_and_the_town_only(): void {
		$groups = $this->reader()->for_order( RestOrderFixtures::order() )['groups'];

		self::assertSame( [ 'code' => 'accra-east', 'name' => 'Accra East' ], $groups[0]['delivery_area'] );
		self::assertSame( [ 'name' => 'East Legon' ], $groups[0]['place'] );
		self::assertSame( $groups[0]['delivery_area'], $groups[1]['delivery_area'] );
		self::assertNull( $groups[2]['delivery_area'], 'Pickup has no Delivery Area.' );
		self::assertNull( $groups[2]['place'] );
	}

	public function test_each_group_of_a_multi_destination_order_has_its_own_town(): void {
		$other = CustomerCartContext::delivery( 10, null, DeliveryAddress::fromInput( PerItemContextFixtures::spintexAddress() ) );
		$group = 'in_warehouse|delivery|10-spintex';
		$line  = RestOrderFixtures::delivery_line( RestOrderFixtures::first_group_id(), 'Standard Delivery' );
		$data  = array_merge( $line->toArray(), [ 'delivery_group_id' => $group, 'matching_location' => $other->delivery_address?->matching->toArray(), 'delivery_address' => $other->delivery_address?->toArray(), 'matching_identity' => $other->matching_identity, 'delivery_location_identity' => $other->delivery_location_identity ] );
		$order = new RestTestOrder(
			[
				'id'             => 81,
				'items'          => [
					RestOrderFixtures::product_item( 1, $line ),
					new \WC_Order_Item_Product( [ 'id' => 2, 'name' => 'Two', 'meta' => [ OrderDeliverySnapshot::META_LINE_SNAPSHOT => (string) wp_json_encode( $data ), OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION => $line->snapshot_version ] ] ),
				],
				'shipping_items' => [
					new RestTestShippingItem( 1, 'Delivery', '10', '0', meta: [ 'cetech_de_group_id' => RestOrderFixtures::first_group_id() ] ),
					new RestTestShippingItem( 2, 'Delivery', '10', '0', meta: [ 'cetech_de_group_id' => $group ] ),
				],
			]
		);

		self::assertSame( [ [ 'name' => 'East Legon' ], [ 'name' => 'Spintex' ] ], array_column( $this->reader()->for_order( $order )['groups'], 'place' ) );
	}

	public function test_an_order_placed_before_per_item_destinations_uses_the_orders_own_town(): void {
		$group = 'in_warehouse|delivery|10';
		$data  = array_merge( RestOrderFixtures::delivery_line( $group, 'Standard Delivery' )->toArray(), [ 'snapshot_version' => '1' ] );
		unset( $data['customer_context_version'], $data['matching_location'], $data['delivery_address'], $data['matching_identity'], $data['delivery_location_identity'], $data['pickup_location_id'] );
		$item  = new \WC_Order_Item_Product( [ 'id' => 1, 'name' => 'One', 'meta' => [ OrderDeliverySnapshot::META_LINE_SNAPSHOT => (string) wp_json_encode( $data ), OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION => '1' ] ] );
		$lines = [ new RestTestShippingItem( 1, 'Delivery', '10', '0', meta: [ 'cetech_de_group_id' => $group ] ) ];

		$place = fn ( array $cities ): mixed => $this->reader()->for_order( new RestTestOrder( [ 'id' => 82, 'items' => [ $item ], 'shipping_items' => $lines ] + $cities ) )['groups'][0]['place'];

		self::assertSame( [ 'name' => 'Tema' ], $place( [ 'shipping_city' => 'Tema', 'billing_city' => 'Accra' ] ) );
		self::assertSame( [ 'name' => 'Accra' ], $place( [ 'billing_city' => 'Accra' ] ) );
		self::assertNull( $place( [] ) );
	}

	public function test_area_name_falls_back_to_the_staff_name_and_a_deleted_area_is_null(): void {
		$this->zones->save( array_merge( RestOrderFixtures::area(), [ 'public_label' => null ] ) );
		self::assertSame( [ 'code' => 'accra-east', 'name' => 'Accra East (staff)' ], $this->reader()->for_order( RestOrderFixtures::order() )['groups'][0]['delivery_area'] );

		$this->zones->hardDelete( 4 );
		$group = $this->reader()->for_order( RestOrderFixtures::order() )['groups'][0];
		self::assertNull( $group['delivery_area'] );
		self::assertSame( [ 'name' => 'East Legon' ], $group['place'] );
	}

	public function test_a_group_known_only_from_its_shipment_takes_the_area_from_the_shipment(): void {
		$this->shipments->create( RestOrderFixtures::shipment( RestOrderFixtures::ORDER_ID, 'in_warehouse|delivery|44', ShipmentStatus::Processing, 3 ) );
		$groups = $this->reader()->for_order( RestOrderFixtures::order() )['groups'];

		self::assertSame( 'accra-east', $groups[3]['delivery_area']['code'] ?? null );
		self::assertNull( $groups[3]['place'] );
	}

	private function reader( ?FrozenOrderPromiseReader $promises = null, ?callable $loader = null ): OrderDeliveryBlockReader {
		return new OrderDeliveryBlockReader(
			new OrderDeliverySnapshotReader(),
			$this->shipments,
			$promises ?? new NullFrozenOrderPromiseReader(),
			self::references(),
			new ShipmentPublicView( self::references() ),
			null,
			$loader,
			$this->zones
		);
	}
}
