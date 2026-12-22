<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Events;

use CetechDeliveryEngine\Application\Api\PublicPayloadGuard;
use CetechDeliveryEngine\Application\Events\AuditEventMapper;
use CetechDeliveryEngine\Application\Events\ShipmentEventMapper;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Events\DomainEvent;
use CetechDeliveryEngine\Domain\Events\DomainEventType;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;

/** Every public event says what its stored row says, and nothing more. */
final class EventMapperTest extends RestTestCase {

	/** The shipment has since been delivered; events of earlier rows must not say so. */
	private function shipment(): Shipment {
		return RestOrderFixtures::shipment( 88, RestOrderFixtures::first_group_id(), ShipmentStatus::Delivered, 1 );
	}

	/** @param array<string, mixed> $row */
	private function shipment_event( array $row, ?Shipment $shipment = null ): ?DomainEvent {
		return ( new ShipmentEventMapper( self::references() ) )->map(
			$row + [
				'id'            => '41',
				'shipment_id'   => '1',
				'from_status'   => null,
				'to_status'     => null,
				'public_note'   => 'Ring the gate bell',
				'internal_note' => 'Supplier Akosua late again',
				'actor_user_id' => '6',
				'source'        => 'staff',
				'event_at'      => '2026-12-20 09:30:00',
				'created_at'    => '2026-12-20 09:30:01',
			],
			$shipment ?? $this->shipment()
		);
	}

	/** @dataProvider statuses */
	public function test_a_status_event_repeats_the_stored_status_and_no_later_one( ShipmentStatus $status ): void {
		$event = $this->shipment_event( [ 'event_type' => 'status_changed', 'from_status' => 'awaiting_fulfilment', 'to_status' => $status->value ] );

		self::assertSame( DomainEventType::ShipmentStatusChanged, $event?->type );
		self::assertSame( $status->value, $event->data['status'] );
		self::assertSame( 'awaiting_fulfilment', $event->data['previous_status'] );
		self::assertFalse( $event->data['correction'] );
		foreach ( ShipmentStatus::cases() as $other ) {
			if ( $other !== $status && ShipmentStatus::AwaitingFulfilment !== $other ) {
				self::assertNotContains( $other->value, $event->data );
			}
		}
	}

	/** @return iterable<string, array{ShipmentStatus}> */
	public static function statuses(): iterable {
		foreach ( ShipmentStatus::cases() as $status ) {
			yield $status->value => [ $status ];
		}
	}

	public function test_a_created_shipment_is_not_reported_as_ready_or_sent(): void {
		$event = $this->shipment_event( [ 'event_type' => 'created', 'to_status' => 'awaiting_fulfilment', 'source' => 'system' ] );

		self::assertSame( DomainEventType::ShipmentCreated, $event?->type );
		self::assertSame( 'awaiting_fulfilment', $event->data['status'] );
		self::assertSame( 'system', $event->data['recorded_by'] );
	}

	public function test_a_staff_correction_is_marked(): void {
		$event = $this->shipment_event( [ 'event_type' => 'status_changed', 'from_status' => 'delivered', 'to_status' => 'dispatched', 'public_note' => ShipmentStatusService::CORRECTION_MARKER ] );

		self::assertTrue( $event?->data['correction'] );
	}

	public function test_tracking_and_estimate_events_say_only_that_something_changed(): void {
		foreach ( [ 'tracking_added' => 'shipment.tracking_updated', 'tracking_updated' => 'shipment.tracking_updated', 'eta_updated' => 'shipment.estimate_updated' ] as $stored => $type ) {
			$event = $this->shipment_event( [ 'event_type' => $stored ] );

			self::assertSame( $type, $event?->type->value );
			self::assertSame( [ 'shipment_id', 'shipment_number', 'order_id', 'group_ref', 'fulfilment_choice', 'recorded_by' ], array_keys( $event->data ) );
		}
	}

	public function test_no_event_carries_a_private_value(): void {
		$shipment = $this->shipment();
		$count    = 0;
		foreach ( ShipmentEventType::cases() as $type ) {
			$event = $this->shipment_event( [ 'event_type' => $type->value, 'to_status' => 'dispatched' ], $shipment );
			if ( null === $event ) {
				self::assertSame( ShipmentEventType::NoteAdded, $type );
				continue;
			}
			++$count;
			$envelope = $event->envelope( 'evt_1' );
			$json     = (string) wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			PublicPayloadGuard::assert_public( $envelope );
			self::assertStringNotContainsString( 'gate bell', $json );
			self::assertStringNotContainsString( 'Akosua', $json );
			self::assertStringNotContainsString( RestOrderFixtures::first_group_id(), $json );
			foreach ( RestOrderFixtures::private_values() as $private ) {
				self::assertStringNotContainsString( (string) $private, $json );
			}
		}
		self::assertSame( 5, $count );
	}

	public function test_an_unknown_row_or_a_missing_shipment_has_no_event(): void {
		self::assertNull( $this->shipment_event( [ 'event_type' => 'something_new' ] ) );
		self::assertNull( $this->shipment_event( [ 'event_type' => 'status_changed', 'to_status' => 'teleported' ] ) );
		self::assertNull( ( new ShipmentEventMapper( self::references() ) )->map( [ 'id' => 1, 'event_type' => 'created' ], null ) );
	}

	/** @param array<string, mixed> $row */
	private function audit_event( array $row ): ?DomainEvent {
		return ( new AuditEventMapper() )->map(
			$row + [
				'id'         => '9',
				'entity_id'  => '77',
				'action'     => 'update',
				'actor_id'   => '6',
				'reason'     => 'Raised after the fuel change',
				'old_value'  => '{"internal_cost":"12.00"}',
				'new_value'  => '{"internal_cost":"15.00"}',
				'created_at' => '2026-12-20 09:30:00',
			]
		);
	}

	public function test_a_settings_event_names_the_area_and_nothing_else(): void {
		$event = $this->audit_event( [ 'entity_type' => 'rate_card' ] );

		self::assertSame( [ 'area' => 'delivery_charges' ], $event?->data );
		self::assertSame( 'configuration:delivery_charges', $event->subject );
	}

	public function test_private_settings_have_no_event(): void {
		foreach ( [ 'supplier', 'origin', 'logistics_profile', 'anything_else', '' ] as $entity ) {
			self::assertNull( $this->audit_event( [ 'entity_type' => $entity ] ), $entity );
		}
	}

	public function test_checkout_pause_events_carry_the_end_time_but_not_the_reason(): void {
		$paused = $this->audit_event( [ 'entity_type' => 'emergency_pause', 'action' => 'emergency_pause.pause', 'new_value' => '{"ends_at":1800000000,"reason":"flood"}' ] );
		self::assertSame( DomainEventType::CheckoutPaused, $paused?->type );
		self::assertSame( [ 'ends_at' => '2027-01-15T08:00:00Z' ], $paused->data );

		$open_ended = $this->audit_event( [ 'entity_type' => 'emergency_pause', 'action' => 'emergency_pause.update', 'new_value' => 'broken' ] );
		self::assertSame( DomainEventType::CheckoutPauseUpdated, $open_ended?->type );
		self::assertSame( [ 'ends_at' => null ], $open_ended->data );

		self::assertSame( [ 'automatic' => false ], $this->audit_event( [ 'entity_type' => 'emergency_pause', 'action' => 'emergency_pause.resume' ] )?->data );
		self::assertSame( [ 'automatic' => true ], $this->audit_event( [ 'entity_type' => 'emergency_pause', 'action' => 'emergency_pause.auto_resume' ] )?->data );
		self::assertNull( $this->audit_event( [ 'entity_type' => 'emergency_pause', 'action' => 'emergency_pause.other' ] ) );
	}

	public function test_the_envelope_shape_is_fixed(): void {
		$event = new DomainEvent( DomainEventType::CheckoutResumed, 'audit_log:9', 'checkout', 9, '2026-12-20 09:30:00', [ 'automatic' => true ] );

		self::assertSame(
			[
				'id'             => 'evt_1',
				'type'           => 'checkout.resumed',
				'schema_version' => 1,
				'timestamp'      => '2026-12-20T09:30:00Z',
				'subject'        => 'checkout',
				'sequence'       => 9,
				'data'           => [ 'automatic' => true ],
			],
			$event->envelope( 'evt_1' )
		);
		foreach ( [ '2026-02-30 00:00:00', '2026-12-20T09:30:00Z', '0000-00-00 00:00:00', '' ] as $bad ) {
			try {
				new DomainEvent( DomainEventType::CheckoutResumed, 'audit_log:9', 'checkout', 9, $bad, [] );
				self::fail( 'A damaged time must be refused: ' . $bad );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	public function test_no_event_type_claims_payment_or_readiness(): void {
		foreach ( DomainEventType::values() as $type ) {
			self::assertDoesNotMatchRegularExpression( '/paid|payment|ready|collected|dispatched|delivered/', $type );
		}
	}
}
