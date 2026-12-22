<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentAggregateWriteResult;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use PHPUnit\Framework\TestCase;

/**
 * Every write to a shipment, its items or its events moves the shipment's `updated_at`, so the
 * REST shipments cursor (`changed_since`, PR #209) and the staff "recently updated" list see it.
 * Before this, `update()` kept the loaded value and item/event writes left the parent untouched.
 */
final class ShipmentChangedSinceTouchTest extends TestCase {

	private const OLD = '2020-01-01 00:00:00';

	/** Far from PHP's clock, so a write stamped by PHP cannot pass for one stamped by the server. */
	private const SERVER = '2031-02-03 04:05:06';

	private FakeWpdb $wpdb;

	private WpdbShipmentRepository $repository;

	protected function setUp(): void {
		parent::setUp();
		$this->repository = ShipmentCreationFixtures::repository();
		$this->wpdb       = $GLOBALS['wpdb'];
	}

	public function test_update_stamps_the_write_time_not_the_loaded_value(): void {
		$shipment = $this->aged_shipment();
		$loaded   = $this->repository->findById( $shipment->id );
		self::assertNotNull( $loaded );
		self::assertSame( self::OLD, $loaded->updated_at );

		$this->repository->update( $loaded );

		$this->assert_touched( $shipment->id );
	}

	public function test_replacing_items_touches_the_parent(): void {
		$shipment = $this->aged_shipment();

		$this->repository->replaceItems( $shipment->id, [ ShipmentItem::create( 0, 44, 502, 1, 11, null, 'Bracket' ) ] );

		$this->assert_touched( $shipment->id );
	}

	public function test_appending_an_event_touches_the_parent(): void {
		$shipment = $this->aged_shipment();

		$this->repository->appendEvent( ShipmentEvent::create( $shipment->id, ShipmentEventType::NoteAdded, ShipmentEventSource::Staff, public_note: 'Packed.' ) );

		$this->assert_touched( $shipment->id );
	}

	public function test_repairing_an_aggregate_touches_it_and_an_already_complete_one_does_not(): void {
		$shipment = $this->aged_shipment();

		$again = $this->write_standard();
		self::assertSame( ShipmentAggregateWriteResult::ALREADY_COMPLETE, $again->status );
		self::assertSame( self::OLD, $this->stored_updated_at( $shipment->id ), 'A no-op aggregate check must not look like a change.' );

		$items = $this->wpdb->table_rows( 'wp_delivery_engine_shipment_items' );
		self::assertNotSame( [], $items );
		$this->wpdb->delete( 'wp_delivery_engine_shipment_items', [ 'shipment_id' => $shipment->id ] );

		$repaired = $this->write_standard();
		self::assertSame( ShipmentAggregateWriteResult::REPAIRED, $repaired->status );
		$this->assert_touched( $shipment->id );
	}

	/**
	 * Promise revisions stamp `updated_at` from the database clock. If these writes used PHP's clock,
	 * a web server running behind would record a later change with an earlier time and hide it.
	 */
	public function test_every_write_uses_the_database_clock(): void {
		$shipment = $this->aged_shipment();

		$this->wpdb->server_utc_now = self::SERVER;
		$loaded                     = $this->repository->findById( $shipment->id );
		self::assertNotNull( $loaded );
		$this->repository->update( $loaded );
		self::assertSame( self::SERVER, $this->stored_updated_at( $shipment->id ) );

		$this->wpdb->server_utc_now = '2031-02-03 04:05:07';
		$this->repository->replaceItems( $shipment->id, [ ShipmentItem::create( 0, 44, 502, 1, 11, null, 'Bracket' ) ] );
		self::assertSame( '2031-02-03 04:05:07', $this->stored_updated_at( $shipment->id ) );

		$this->wpdb->server_utc_now = '2031-02-03 04:05:08';
		$this->repository->appendEvent( ShipmentEvent::create( $shipment->id, ShipmentEventType::NoteAdded, ShipmentEventSource::Staff, public_note: 'Packed.' ) );
		self::assertSame( '2031-02-03 04:05:08', $this->stored_updated_at( $shipment->id ) );
	}

	public function test_a_new_shipment_uses_the_database_clock(): void {
		$this->wpdb->server_utc_now = self::SERVER;

		$created = $this->write_standard();

		self::assertSame( ShipmentAggregateWriteResult::CREATED, $created->status );
		self::assertSame( self::SERVER, $this->stored_updated_at( $created->shipment->id ) );
	}

	public function test_an_unusable_database_time_falls_back_to_the_php_clock(): void {
		$shipment                   = $this->aged_shipment();
		$this->wpdb->server_utc_now = '';
		$loaded                     = $this->repository->findById( $shipment->id );
		self::assertNotNull( $loaded );

		$this->repository->update( $loaded );

		$this->assert_touched( $shipment->id );
	}

	private function aged_shipment(): Shipment {
		$created = $this->write_standard();
		self::assertSame( ShipmentAggregateWriteResult::CREATED, $created->status );
		$this->wpdb->update( 'wp_delivery_engine_shipments', [ 'updated_at' => self::OLD ], [ 'id' => $created->shipment->id ] );
		self::assertSame( self::OLD, $this->stored_updated_at( $created->shipment->id ) );

		return $created->shipment;
	}

	private function assert_touched( int $shipment_id ): void {
		$stored = $this->stored_updated_at( $shipment_id );
		self::assertNotSame( self::OLD, $stored );
		self::assertGreaterThanOrEqual( time() - 60, (int) strtotime( $stored . ' UTC' ) );
	}

	private function stored_updated_at( int $shipment_id ): string {
		foreach ( $this->wpdb->table_rows( 'wp_delivery_engine_shipments' ) as $row ) {
			if ( (int) ( $row['id'] ?? 0 ) === $shipment_id ) {
				return (string) ( $row['updated_at'] ?? '' );
			}
		}
		self::fail( 'Shipment row not found.' );
	}

	private function write_standard(): ShipmentAggregateWriteResult {
		return $this->repository->ensureCompleteAggregate(
			Shipment::create(
				order_id: 44,
				delivery_group_id: 'international|delivery|12',
				status: ShipmentStatus::AwaitingFulfilment,
				fulfilment_availability: 'international',
				fulfilment_choice: 'delivery',
				delivery_offer_id: 12,
				delivery_offer_public_label: 'International Air',
				currency_code: 'GBP',
				customer_paid_shipping_amount: '25.0000',
				eta_original: '5-7 business days',
				shipment_number: '44-D1'
			),
			[
				ShipmentItem::create( 0, 44, 501, 1, 10, null, 'Widget' ),
			]
		);
	}
}
