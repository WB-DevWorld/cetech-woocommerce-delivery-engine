<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\ApiWriteRefusal;
use CetechDeliveryEngine\Application\Api\PublicPayloadGuard;
use CetechDeliveryEngine\Application\Order\DeliveryQuoteSnapshotEnvelope;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Tests\Support\Rest\RestApiHarness;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use CetechDeliveryEngine\Tests\Unit\Order\PromiseSnapshotFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The writes end to end, over the real shipment services.
 */
final class ShipmentWritesTest extends RestTestCase {

	private const ORDER = RestOrderFixtures::ORDER_ID;

	private RestApiHarness $api;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options'] = [];
		$this->api                         = new RestApiHarness();
		$this->api->caps                   = [ 'update_shipment_status', 'manage_shipments' ];
		$this->api->user_id                = 3;
	}

	public function test_a_status_change_is_applied_once_and_recorded_under_the_caller(): void {
		$shipment = $this->shipment( ShipmentStatus::Processing );
		$body     = [ 'status' => 'dispatched', 'expected_status' => 'processing', 'reason' => 'Left with the rider' ];

		$first = $this->change( $shipment->id, $body );
		$again = $this->change( $shipment->id, $body );

		self::assertSame( [ 200, 'dispatched' ], [ $first->get_status(), $first->get_data()['status'] ] );
		self::assertArrayNotHasKey( 'Idempotency-Replayed', $first->get_headers() );
		self::assertSame( [ 200, 'true' ], [ $again->get_status(), $again->get_headers()['Idempotency-Replayed'] ?? null ] );
		self::assertSame( $first->get_data(), $again->get_data() );

		$events = array_values( array_filter( $this->api->shipments->findEvents( $shipment->id ), static fn ( $event ): bool => $event->event_type->is( ShipmentEventType::StatusChanged ) ) );
		self::assertCount( 1, $events );
		self::assertSame( [ ShipmentEventSource::Staff, 3, 'Left with the rider' ], [ $events[0]->source, $events[0]->actor_user_id, $events[0]->internal_note ] );
	}

	public function test_a_replay_shows_the_first_answer_after_the_shipment_moved_on(): void {
		$shipment = $this->shipment( ShipmentStatus::Processing );
		$this->change( $shipment->id, [ 'status' => 'dispatched' ] );
		$this->change( $shipment->id, [ 'status' => 'in_transit' ], 'fixture-key-0002' );

		self::assertSame( 'dispatched', $this->change( $shipment->id, [ 'status' => 'dispatched' ] )->get_data()['status'] );
		self::assertSame( ShipmentStatus::InTransit, $this->api->shipments->findById( $shipment->id )?->status );
	}

	/**
	 * @return iterable<string, array{0: ShipmentStatus, 1: array<string, mixed>, 2: int, 3: string, 4: array<string, string>}>
	 */
	public static function refused_status_changes(): iterable {
		yield 'unknown status' => [ ShipmentStatus::Processing, [ 'status' => 'lost' ], 400, ApiWriteRefusal::INVALID_STATUS, [] ];
		yield 'no status' => [ ShipmentStatus::Processing, [], 400, ApiWriteRefusal::INVALID_STATUS, [] ];
		yield 'unknown expected status' => [ ShipmentStatus::Processing, [ 'status' => 'dispatched', 'expected_status' => 'lost' ], 400, ApiWriteRefusal::INVALID_STATUS, [] ];
		yield 'somebody changed it first' => [ ShipmentStatus::Delayed, [ 'status' => 'dispatched', 'expected_status' => 'processing', 'reason' => 'x' ], 409, ApiWriteRefusal::STATUS_CONFLICT, [ 'current_status' => 'delayed' ] ];
		yield 'a step is skipped' => [ ShipmentStatus::AwaitingFulfilment, [ 'status' => 'delivered' ], 409, ApiWriteRefusal::STATUS_CHANGE_NOT_ALLOWED, [ 'current_status' => 'awaiting_fulfilment' ] ];
		yield 'backwards' => [ ShipmentStatus::Delivered, [ 'status' => 'in_transit', 'reason' => 'x' ], 409, ApiWriteRefusal::STATUS_CHANGE_NOT_ALLOWED, [ 'current_status' => 'delivered' ] ];
		yield 'cancelled without a reason' => [ ShipmentStatus::Processing, [ 'status' => 'cancelled' ], 400, ApiWriteRefusal::REASON_REQUIRED, [] ];
	}

	/**
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $facts
	 */
	#[DataProvider( 'refused_status_changes' )]
	public function test_a_refused_status_change_changes_nothing( ShipmentStatus $from, array $body, int $http, string $code, array $facts ): void {
		$shipment = $this->shipment( $from );
		$response = $this->change( $shipment->id, $body );

		self::assertSame( [ $http, $code ], [ $response->get_status(), $response->get_data()['code'] ] );
		self::assertSame( [ 'status' => $http ] + $facts, $response->get_data()['data'] );
		self::assertSame( $from, $this->api->shipments->findById( $shipment->id )?->status );
		self::assertSame( [], $this->api->idempotency->records, 'A refusal does not use up the key.' );
	}

	public function test_a_late_delivery_report_keeps_the_real_time(): void {
		$shipment = $this->shipment( ShipmentStatus::OutForDelivery );
		$real     = time() - 5 * 3600;
		$response = $this->change( $shipment->id, [ 'status' => 'delivered', 'occurred_at' => gmdate( 'Y-m-d\TH:i:s', $real + 3600 ) . '+01:00' ] );

		self::assertSame( [ 200, gmdate( 'Y-m-d\TH:i:s\Z', $real ) ], [ $response->get_status(), $response->get_data()['delivered_at'] ] );
		$event = $this->api->shipments->findEvents( $shipment->id )[0];
		self::assertGreaterThan( gmdate( 'Y-m-d H:i:s', $real + 3600 ), $event->event_at, 'The history keeps the time it was recorded.' );
		self::assertSame( 422, $this->change( $shipment->id, [ 'status' => 'delivered' ] )->get_status() );
	}

	public function test_a_reported_dispatch_time_is_stored_and_a_missing_one_is_now(): void {
		$real     = time() - 5 * 3600;
		$shipment = $this->shipment( ShipmentStatus::Processing );
		$response = $this->change( $shipment->id, [ 'status' => 'dispatched', 'occurred_at' => gmdate( 'Y-m-d\TH:i:s', $real + 3600 ) . '+01:00' ] );
		self::assertSame( [ 200, gmdate( 'Y-m-d\TH:i:s\Z', $real ), null ], [ $response->get_status(), $response->get_data()['dispatched_at'], $response->get_data()['delivered_at'] ] );

		$other = $this->api->shipments->create( RestOrderFixtures::shipment( 4009, 'in_warehouse|delivery|1', ShipmentStatus::Processing, 1 ) );
		self::assertNotNull( $this->change( $other->id, [ 'status' => 'dispatched' ], 'fixture-key-2001' )->get_data()['dispatched_at'] );
	}

	public function test_a_typed_dispatch_date_stays_and_goods_that_came_back_get_a_new_one(): void {
		$shipment = $this->shipment( ShipmentStatus::Processing );
		$this->api->shipments->updateFieldsWithEvent( $shipment->id, [ 'dispatch_at' => '2026-11-21 08:00:00' ], [] );
		self::assertSame( '2026-11-21T08:00:00Z', $this->change( $shipment->id, [ 'status' => 'dispatched' ], 'fixture-key-3001' )->get_data()['dispatched_at'] );

		foreach ( [ 'out_for_delivery', 'failed_attempt', 'returned_to_store', 'processing' ] as $n => $status ) {
			$response = $this->change( $shipment->id, [ 'status' => $status, 'reason' => 'x' ], 'fixture-key-301' . $n );
		}
		self::assertNull( $response->get_data()['dispatched_at'] );
		self::assertNotNull( $this->change( $shipment->id, [ 'status' => 'dispatched' ], 'fixture-key-3020' )->get_data()['dispatched_at'] );
	}

	public function test_a_delivery_without_a_time_is_recorded_as_now_and_a_fast_clock_too(): void {
		foreach ( [ [], [ 'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 200 ) ] ] as $n => $extra ) {
			$shipment = $this->api->shipments->create( RestOrderFixtures::shipment( 4001 + $n, 'in_warehouse|delivery|1', ShipmentStatus::OutForDelivery, 1 ) );
			$before   = gmdate( 'Y-m-d\TH:i:s\Z' );
			$shown    = $this->change( $shipment->id, [ 'status' => 'delivered' ] + $extra, 'fixture-key-100' . $n )->get_data()['delivered_at'];

			self::assertGreaterThanOrEqual( $before, $shown );
			self::assertLessThanOrEqual( gmdate( 'Y-m-d\TH:i:s\Z' ), $shown );
		}
	}

	public function test_an_unusable_delivery_time_is_refused(): void {
		$shipment = $this->shipment( ShipmentStatus::OutForDelivery );
		foreach ( [
			[ 'delivered', gmdate( 'Y-m-d\TH:i:s\Z', time() + 600 ) ],
			[ 'delivered', gmdate( 'Y-m-d\TH:i:s\Z', time() - 31 * 86400 ) ],
			[ 'delivered', gmdate( 'Y-m-d\TH:i:s' ) ],
			[ 'delivered', 'yesterday' ],
			[ 'delivered', '' ],
			[ 'failed_attempt', gmdate( 'Y-m-d\TH:i:s\Z' ) ],
		] as [ $status, $time ] ) {
			$response = $this->change( $shipment->id, [ 'status' => $status, 'occurred_at' => $time, 'reason' => 'x' ] );
			self::assertSame( [ 400, ApiWriteRefusal::INVALID_OCCURRED_AT ], [ $response->get_status(), $response->get_data()['code'] ], $time );
		}
		self::assertSame( ShipmentStatus::OutForDelivery, $this->api->shipments->findById( $shipment->id )?->status );
	}

	public function test_the_status_it_already_has_is_accepted_without_a_new_event(): void {
		$shipment = $this->shipment( ShipmentStatus::Dispatched );
		$response = $this->change( $shipment->id, [ 'status' => 'dispatched', 'expected_status' => 'processing' ] );

		self::assertSame( [ 200, 'dispatched' ], [ $response->get_status(), $response->get_data()['status'] ] );
		self::assertSame( [], $this->api->shipments->findEvents( $shipment->id ) );
	}

	public function test_tracking_details_are_set_once_and_recorded_under_the_caller(): void {
		$shipment = $this->tracked();
		$body     = [ 'carrier' => 'Example Courier', 'tracking_number' => 'EX-1', 'tracking_url' => 'https://courier.example/EX-1' ];

		$first = $this->track( $shipment->id, $body );
		$again = $this->track( $shipment->id, $body );

		self::assertSame( [ 200, 'Example Courier', 'EX-1', 'https://courier.example/EX-1' ], [ $first->get_status(), $first->get_data()['carrier'], $first->get_data()['tracking_number'], $first->get_data()['tracking_url'] ] );
		self::assertSame( [ $first->get_data(), 'true' ], [ $again->get_data(), $again->get_headers()['Idempotency-Replayed'] ?? null ] );
		self::assertSame( [], PublicPayloadGuard::violations( $first->get_data() ) );

		$events = $this->tracking_events( $shipment->id );
		self::assertCount( 1, $events );
		self::assertSame( [ ShipmentEventSource::Staff, 3 ], [ $events[0]->source, $events[0]->actor_user_id ] );
		$after = $this->api->shipments->findById( $shipment->id );
		self::assertSame( [ $shipment->status, '2026-12-01 09:41:07', 'Ask  for Ama' ], [ $after?->status, $after?->dispatch_at, $after?->public_note ], 'Nothing else moves, not even the time of day.' );
	}

	public function test_only_the_sent_tracking_details_change_and_null_clears(): void {
		$shipment = $this->tracked( 'OLD-1', 'https://courier.example/OLD-1', 'Old Courier' );

		$this->track( $shipment->id, [ 'tracking_number' => 'NEW-1' ] );
		$after = $this->api->shipments->findById( $shipment->id );
		self::assertSame( [ 'Old Courier', 'NEW-1', 'https://courier.example/OLD-1' ], [ $after?->tracking_carrier_display, $after?->tracking_number, $after?->tracking_url ] );

		$cleared = $this->track( $shipment->id, [ 'tracking_url' => null, 'carrier' => '' ], 'fixture-key-0002' );
		self::assertSame( [ 200, null, 'NEW-1', null ], [ $cleared->get_status(), $cleared->get_data()['carrier'], $cleared->get_data()['tracking_number'], $cleared->get_data()['tracking_url'] ] );
	}

	public function test_leaving_a_field_out_and_clearing_it_are_different_requests(): void {
		$shipment = $this->tracked( 'OLD-1', null, 'Old Courier' );
		$this->track( $shipment->id, [ 'tracking_number' => 'NEW-1' ] );
		$response = $this->track( $shipment->id, [ 'tracking_number' => 'NEW-1', 'carrier' => null ] );

		self::assertSame( [ 422, ApiWriteRefusal::IDEMPOTENCY_KEY_REUSED ], [ $response->get_status(), $response->get_data()['code'] ] );
		self::assertSame( 'Old Courier', $this->api->shipments->findById( $shipment->id )?->tracking_carrier_display );
	}

	/**
	 * @return iterable<string, array{0: array<string, mixed>, 1: int, 2: string}>
	 */
	public static function refused_tracking(): iterable {
		yield 'nothing to set' => [ [], 400, ApiWriteRefusal::INVALID_TRACKING ];
		yield 'only expectations' => [ [ 'expected_carrier' => 'Old Courier' ], 400, ApiWriteRefusal::INVALID_TRACKING ];
		yield 'script link' => [ [ 'tracking_url' => 'javascript:alert(1)' ], 400, ApiWriteRefusal::INVALID_TRACKING ];
		yield 'link with a user name' => [ [ 'tracking_url' => 'https://user@courier.example/1' ], 400, ApiWriteRefusal::INVALID_TRACKING ];
		yield 'number too long' => [ [ 'tracking_number' => str_repeat( '1', 192 ) ], 400, ApiWriteRefusal::INVALID_TRACKING ];
		yield 'number changed first' => [ [ 'tracking_number' => 'NEW-1', 'expected_tracking_number' => 'OTHER' ], 409, ApiWriteRefusal::TRACKING_CONFLICT ];
		yield 'expected none' => [ [ 'tracking_number' => 'NEW-1', 'expected_tracking_number' => null ], 409, ApiWriteRefusal::TRACKING_CONFLICT ];
		yield 'another field changed first' => [ [ 'tracking_number' => 'NEW-1', 'expected_tracking_number' => 'OLD-1', 'expected_carrier' => 'Other' ], 409, ApiWriteRefusal::TRACKING_CONFLICT ];
	}

	/**
	 * @param array<string, mixed> $body
	 */
	#[DataProvider( 'refused_tracking' )]
	public function test_refused_tracking_changes_nothing( array $body, int $http, string $code ): void {
		$shipment = $this->tracked( 'OLD-1', 'https://courier.example/OLD-1', 'Old Courier' );
		$response = $this->track( $shipment->id, $body );
		$facts    = 409 === $http ? [ 'current_carrier' => 'Old Courier', 'current_tracking_number' => 'OLD-1', 'current_tracking_url' => 'https://courier.example/OLD-1' ] : [];

		self::assertSame( [ $http, $code ], [ $response->get_status(), $response->get_data()['code'] ] );
		self::assertSame( [ 'status' => $http ] + $facts, $response->get_data()['data'] );
		self::assertSame( 'OLD-1', $this->api->shipments->findById( $shipment->id )?->tracking_number );
		self::assertSame( [], $this->tracking_events( $shipment->id ) );
		self::assertSame( [], $this->api->idempotency->records, 'A refusal does not use up the key.' );
	}

	public function test_met_expectations_and_details_already_stored_are_accepted(): void {
		$shipment = $this->tracked( 'OLD-1', null, 'Old Courier' );
		$changed  = $this->track( $shipment->id, [ 'tracking_number' => 'NEW-1', 'expected_tracking_number' => 'OLD-1', 'expected_carrier' => 'Old Courier', 'expected_tracking_url' => null ] );
		$same     = $this->track( $shipment->id, [ 'tracking_number' => 'NEW-1', 'expected_tracking_number' => 'OLD-1' ], 'fixture-key-0002' );

		self::assertSame( [ 200, 200 ], [ $changed->get_status(), $same->get_status() ] );
		self::assertCount( 1, $this->tracking_events( $shipment->id ) );
	}

	public function test_a_pickup_or_unknown_shipment_gets_no_tracking(): void {
		$pickup   = $this->api->shipments->create( Shipment::create( 4001, 'in_store|store_pickup|1', fulfilment_choice: 'store_pickup', shipment_number: '4001-P1' ) );
		$response = $this->track( $pickup->id, [ 'carrier' => 'Example Courier' ] );

		self::assertSame( [ 409, ApiWriteRefusal::PICKUP_HAS_NO_TRACKING ], [ $response->get_status(), $response->get_data()['code'] ] );
		self::assertSame( RestErrors::SHIPMENT_NOT_FOUND, $this->track( 999, [ 'carrier' => 'Example Courier' ] )->get_data()['code'] );
	}

	public function test_tracking_needs_the_shipment_capability_a_key_and_the_switch(): void {
		$shipment = $this->tracked();
		$body     = [ 'tracking_number' => 'EX-1' ];
		self::assertSame( 400, $this->track( $shipment->id, $body, null )->get_status() );

		$this->api->caps = [ 'read_private_shop_orders', 'edit_shop_orders', 'update_shipment_status' ];
		self::assertSame( 403, $this->track( $shipment->id, $body )->get_status() );
		$this->api->user_id = 0;
		self::assertSame( 401, $this->track( $shipment->id, $body )->get_status() );

		$this->api->caps    = [ 'manage_shipments' ];
		$this->api->user_id = 3;
		$this->api->flags->set( 'enable_shipment_records', false );
		self::assertSame( ApiWriteRefusal::SHIPMENTS_DISABLED, $this->track( $shipment->id, $body )->get_data()['code'] );
		self::assertNull( $this->api->shipments->findById( $shipment->id )?->tracking_number );
	}

	public function test_a_body_id_never_redirects_a_write(): void {
		$target = $this->shipment( ShipmentStatus::Processing );
		$other  = $this->api->shipments->create( RestOrderFixtures::shipment( 4002, 'in_warehouse|delivery|2', ShipmentStatus::Processing, 2 ) );
		$this->change( $target->id, [ 'status' => 'dispatched', 'id' => (string) $other->id ] );

		self::assertSame( ShipmentStatus::Dispatched, $this->api->shipments->findById( $target->id )?->status );
		self::assertSame( ShipmentStatus::Processing, $this->api->shipments->findById( $other->id )?->status );
	}

	public function test_a_pay_on_delivery_order_gets_one_shipment_per_delivery_group_once(): void {
		$this->order( 'cod' );
		$first = $this->create();

		self::assertSame( [ 201, self::ORDER, 'created' ], [ $first->get_status(), $first->get_data()['order_id'], $first->get_data()['outcome'] ] );
		self::assertCount( 2, $first->get_data()['shipments'], 'The pickup group gets no shipment.' );
		self::assertSame( [ 'awaiting_fulfilment', 'awaiting_fulfilment' ], array_column( $first->get_data()['shipments'], 'status' ) );
		$replay = $this->create();
		self::assertSame( [ 201, $first->get_data(), 'true' ], [ $replay->get_status(), $replay->get_data(), $replay->get_headers()['Idempotency-Replayed'] ?? null ] );

		$new_key = $this->create( key: 'fixture-key-0002' );
		self::assertSame( [ 200, 'already_exists' ], [ $new_key->get_status(), $new_key->get_data()['outcome'] ] );
		self::assertSame( array_column( $first->get_data()['shipments'], 'id' ), array_column( $new_key->get_data()['shipments'], 'id' ) );

		$stored = $this->api->shipments->findByOrderId( self::ORDER );
		self::assertCount( 2, $stored );
		foreach ( $stored as $shipment ) {
			$events = $this->api->shipments->findEvents( $shipment->id );
			self::assertSame( [ ShipmentEventSource::Staff, 3 ], [ $events[0]->source, $events[0]->actor_user_id ] );
		}
	}

	public function test_creation_is_refused_for_orders_it_does_not_cover(): void {
		$this->order( 'paystack' );
		$prepaid = $this->create();
		self::assertSame( [ 409, ApiWriteRefusal::NOT_PAY_ON_DELIVERY ], [ $prepaid->get_status(), $prepaid->get_data()['code'] ] );

		$this->order( 'cod', 'cancelled' );
		$cancelled = $this->create();
		self::assertSame( [ 409, ApiWriteRefusal::ORDER_NOT_ELIGIBLE, 'cancelled' ], [ $cancelled->get_status(), $cancelled->get_data()['code'], $cancelled->get_data()['data']['order_status'] ] );

		$this->api->orders[ self::ORDER ] = new \WC_Order( [ 'id' => self::ORDER, 'status' => 'processing', 'payment_method' => 'cod' ] );
		$foreign                          = $this->create();
		self::assertSame( [ 409, ApiWriteRefusal::NO_DELIVERY_RECORD ], [ $foreign->get_status(), $foreign->get_data()['code'] ] );

		self::assertSame( RestErrors::ORDER_NOT_FOUND, $this->create( 404 )->get_data()['code'] );
		self::assertSame( RestErrors::SHIPMENT_NOT_FOUND, $this->change( 999, [ 'status' => 'dispatched' ] )->get_data()['code'] );
		self::assertSame( [], $this->api->shipments->findByOrderId( self::ORDER ) );
	}

	public function test_a_service_promise_order_is_left_to_staff_without_recording_a_failure(): void {
		$order = new \WC_Order(
			[
				'id'             => self::ORDER,
				'status'         => 'processing',
				'payment_method' => 'cod',
				'meta'           => [
					OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT   => (string) wp_json_encode( PromiseSnapshotFixtures::package() ),
					OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION => '3',
					DeliveryQuoteSnapshotEnvelope::META_FORMAT         => '2',
				],
			]
		);
		$this->api->orders[ self::ORDER ] = $order;
		$before                           = serialize( $order );
		$response                         = $this->create();

		self::assertSame( [ 409, ApiWriteRefusal::STAFF_CREATION_REQUIRED ], [ $response->get_status(), $response->get_data()['code'] ] );
		self::assertSame( $before, serialize( $order ) );
	}

	public function test_writes_are_refused_while_shipment_records_are_off(): void {
		$shipment = $this->shipment( ShipmentStatus::Processing );
		$this->order( 'cod' );
		$this->api->flags->set( 'enable_shipment_records', false );

		foreach ( [ $this->change( $shipment->id, [ 'status' => 'dispatched' ] ), $this->create( key: 'fixture-key-0002' ) ] as $response ) {
			self::assertSame( [ 409, ApiWriteRefusal::SHIPMENTS_DISABLED ], [ $response->get_status(), $response->get_data()['code'] ] );
		}
	}

	public function test_permission_and_key_are_checked_before_anything_is_written(): void {
		$shipment = $this->shipment( ShipmentStatus::Processing );
		$this->order( 'cod' );
		self::assertSame( 400, $this->change( $shipment->id, [ 'status' => 'dispatched' ], null )->get_status() );
		self::assertSame( 400, $this->create( key: null )->get_status() );

		$this->api->caps = [ 'read_private_shop_orders', 'edit_shop_orders' ];
		self::assertSame( 403, $this->change( $shipment->id, [ 'status' => 'dispatched' ] )->get_status() );
		self::assertSame( 403, $this->create()->get_status() );
		$this->api->user_id = 0;
		self::assertSame( 401, $this->create()->get_status() );

		self::assertSame( ShipmentStatus::Processing, $this->api->shipments->findById( $shipment->id )?->status );
		self::assertSame( [], $this->api->shipments->findByOrderId( self::ORDER ) );
		self::assertSame( [], $this->api->idempotency->records );
	}

	public function test_a_storage_failure_writes_nothing_and_asks_for_a_repeat(): void {
		$shipment                      = $this->shipment( ShipmentStatus::Processing );
		$this->api->idempotency->fails = true;
		$response                      = $this->change( $shipment->id, [ 'status' => 'dispatched' ] );

		self::assertSame( [ 500, RestErrors::WRITE_FAILED ], [ $response->get_status(), $response->get_data()['code'] ] );
		self::assertSame( ShipmentStatus::Processing, $this->api->shipments->findById( $shipment->id )?->status );
	}

	public function test_no_private_value_in_an_answer_or_a_stored_record(): void {
		$this->order( 'cod' );
		$created  = $this->create();
		$existing = $this->api->shipments->create( RestOrderFixtures::shipment( 4001, 'in_warehouse|delivery|1', ShipmentStatus::Processing, 1 ) );
		$changed  = $this->change( $existing->id, [ 'status' => 'dispatched', 'reason' => RestOrderFixtures::PRIVATE_NOTE ], 'fixture-key-0002' );
		$records  = implode( "\n", $this->api->idempotency->records );

		self::assertSame( [ 201, 200, 2 ], [ $created->get_status(), $changed->get_status(), count( $this->api->idempotency->records ) ] );
		foreach ( [ $created, $changed ] as $response ) {
			self::assertSame( [], PublicPayloadGuard::violations( $response->get_data() ) );
			foreach ( RestOrderFixtures::private_values() as $private ) {
				self::assertStringNotContainsString( $private, (string) wp_json_encode( $response->get_data() ) );
				self::assertStringNotContainsString( $private, $records );
			}
		}
	}

	private function shipment( ShipmentStatus $status ): Shipment {
		return $this->api->shipments->create( RestOrderFixtures::shipment( 4001, 'in_warehouse|delivery|1', $status, 1 ) );
	}

	private function tracked( ?string $number = null, ?string $url = null, ?string $carrier = null ): Shipment {
		return $this->api->shipments->create(
			RestOrderFixtures::shipment( 4001, 'in_warehouse|delivery|1', ShipmentStatus::Processing, 1 )->withTrackingDetails( $number, $url, $carrier, '2026-12-01 09:41:07', 'Ask  for Ama' )
		);
	}

	/**
	 * @return list<\CetechDeliveryEngine\Domain\Shipment\ShipmentEvent>
	 */
	private function tracking_events( int $id ): array {
		return array_values( array_filter( $this->api->shipments->findEvents( $id ), static fn ( $event ): bool => $event->event_type->is( ShipmentEventType::TrackingAdded ) || $event->event_type->is( ShipmentEventType::TrackingUpdated ) ) );
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function track( int $id, array $body, ?string $key = 'fixture-key-0001' ): \WP_REST_Response {
		return $this->api->post( '/cetech-de/v1/shipments/' . $id . '/tracking', $body, $key );
	}

	private function order( string $payment_method, string $status = 'processing' ): void {
		$this->api->orders[ self::ORDER ] = RestOrderFixtures::order( payment_method: $payment_method, status: $status );
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function change( int $id, array $body, ?string $key = 'fixture-key-0001' ): \WP_REST_Response {
		return $this->api->post( '/cetech-de/v1/shipments/' . $id . '/status', $body, $key );
	}

	private function create( int $order_id = self::ORDER, ?string $key = 'fixture-key-0001' ): \WP_REST_Response {
		return $this->api->post( '/cetech-de/v1/orders/' . $order_id . '/shipments', [], $key );
	}
}
