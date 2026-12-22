<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Events;

use CetechDeliveryEngine\Application\Events\AuditEventMapper;
use CetechDeliveryEngine\Application\Events\ShipmentEventMapper;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Events\DomainEvent;
use CetechDeliveryEngine\Domain\Events\DomainEventType;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;

/** The published event contract and the real events must agree. */
final class AsyncApiDocumentTest extends RestTestCase {

	/** @var array<string, mixed> */
	private array $document;

	protected function setUp(): void {
		parent::setUp();
		$this->document = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/docs/api/cetech-de-events-v1.asyncapi.json' ), true, 512, JSON_THROW_ON_ERROR );
	}

	public function test_every_event_type_is_documented_and_no_other(): void {
		self::assertSame( DomainEventType::values(), array_keys( $this->document['components']['messages'] ) );
		self::assertSame( DomainEventType::values(), array_keys( $this->document['channels']['webhook']['messages'] ) );
		$guide = (string) file_get_contents( dirname( __DIR__, 3 ) . '/docs/api/EVENTS.md' );
		foreach ( DomainEventType::values() as $type ) {
			self::assertStringContainsString( '`' . $type . '`', $guide );
		}
	}

	public function test_real_events_have_exactly_the_documented_fields(): void {
		$envelope = $this->document['components']['schemas']['envelope'];
		foreach ( $this->events() as $event ) {
			$sent = $event->envelope( 'evt_' . str_repeat( 'a', 32 ) );
			self::assertSame( $envelope['required'], array_keys( $sent ) );
			self::assertSame( $envelope['properties']['schema_version']['const'], $sent['schema_version'] );
			$reference = $this->document['components']['messages'][ $sent['type'] ]['payload']['allOf'][1]['properties']['data']['$ref'];
			$schema    = $this->document['components']['schemas'][ basename( $reference ) ];
			self::assertSame( $schema['required'], array_keys( $sent['data'] ), $sent['type'] );
			foreach ( $sent['data'] as $field => $value ) {
				$property = $schema['properties'][ $field ];
				self::assertContains( [ 'integer' => 'integer', 'string' => 'string', 'boolean' => 'boolean', 'NULL' => 'null' ][ gettype( $value ) ], (array) $property['type'], $field );
				if ( isset( $property['enum'] ) ) {
					self::assertContains( $value, $property['enum'], $field );
				}
			}
			$seen[ $sent['type'] ] = true;
		}
		// order.delivery_frozen is checked field by field in OrderFreezeCaptureTest.
		self::assertSame( [ 'order.delivery_frozen' ], array_values( array_diff( DomainEventType::values(), array_keys( $seen ?? [] ) ) ) );
	}

	public function test_documented_values_match_the_code(): void {
		$schemas = $this->document['components']['schemas'];
		self::assertSame( array_column( ShipmentStatus::cases(), 'value' ), $schemas['shipment_status']['properties']['status']['enum'] );
		self::assertSame( [ ...array_column( ShipmentEventSource::cases(), 'value' ), null ], $schemas['shipment_change']['properties']['recorded_by']['enum'] );
	}

	/** @return list<DomainEvent> */
	private function events(): array {
		$shipment = RestOrderFixtures::shipment( 88, RestOrderFixtures::first_group_id(), ShipmentStatus::Dispatched, 1 );
		$mapper   = new ShipmentEventMapper( self::references() );
		$audit    = new AuditEventMapper();
		$events   = [];
		foreach ( [ 'created', 'status_changed', 'tracking_added', 'eta_updated' ] as $type ) {
			$events[] = $mapper->map( [ 'id' => 5, 'event_type' => $type, 'to_status' => 'dispatched', 'source' => 'staff', 'event_at' => '2026-12-20 09:30:00' ], $shipment );
		}
		foreach ( [ 'delivery_offer', 'destination_zone', 'pickup_location', 'product_delivery_rule', 'configuration_scope', 'rate_card' ] as $entity ) {
			$events[] = $audit->map( [ 'id' => 5, 'entity_type' => $entity, 'action' => 'update', 'created_at' => '2026-12-20 09:30:00' ] );
		}
		foreach ( [ 'pause', 'update', 'resume', 'auto_resume' ] as $action ) {
			$events[] = $audit->map( [ 'id' => 5, 'entity_type' => 'emergency_pause', 'action' => 'emergency_pause.' . $action, 'new_value' => '{"ends_at":1800000000}', 'created_at' => '2026-12-20 09:30:00' ] );
		}
		self::assertNotContains( null, $events );

		return $events;
	}
}
