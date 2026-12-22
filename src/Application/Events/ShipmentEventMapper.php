<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Events;

use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Events\DomainEvent;
use CetechDeliveryEngine\Domain\Events\DomainEventType;
use CetechDeliveryEngine\Domain\Shipment\Shipment;

/**
 * Turns one shipment history row into a public event.
 *
 * Status facts come from the history row, never from the shipment's current state, so a late event
 * still says what happened then. Notes, reasons and staff ids are never copied. Note rows have no
 * public event.
 */
final class ShipmentEventMapper {

	public const SOURCE = 'shipment_event';

	public function __construct( private readonly PublicGroupReference $references ) {
	}

	/**
	 * @param array<string, mixed> $row A `shipment_events` row.
	 */
	public function map( array $row, ?Shipment $shipment ): ?DomainEvent {
		if ( null === $shipment ) {
			return null;
		}
		$id   = (int) $row['id'];
		$data = [
			'shipment_id'       => $shipment->id,
			'shipment_number'   => $shipment->shipment_number,
			'order_id'          => $shipment->order_id,
			'group_ref'         => $this->references->for_group( $shipment->order_id, $shipment->delivery_group_id ),
			'fulfilment_choice' => FulfilmentChoice::tryFrom( $shipment->fulfilment_choice )?->value,
			'recorded_by'       => ShipmentEventSource::tryFrom( (string) ( $row['source'] ?? '' ) )?->value,
		];

		switch ( ShipmentEventType::tryFrom( (string) ( $row['event_type'] ?? '' ) ) ) {
			case ShipmentEventType::Created:
				$type           = DomainEventType::ShipmentCreated;
				$data['status'] = ( ShipmentStatus::tryFrom( (string) ( $row['to_status'] ?? '' ) ) ?? ShipmentStatus::AwaitingFulfilment )->value;
				break;
			case ShipmentEventType::StatusChanged:
				$to = ShipmentStatus::tryFrom( (string) ( $row['to_status'] ?? '' ) );
				if ( null === $to ) {
					return null;
				}
				$type                    = DomainEventType::ShipmentStatusChanged;
				$data['previous_status'] = ShipmentStatus::tryFrom( (string) ( $row['from_status'] ?? '' ) )?->value;
				$data['status']          = $to->value;
				$data['correction']      = ShipmentStatusService::CORRECTION_MARKER === ( $row['public_note'] ?? null );
				break;
			case ShipmentEventType::TrackingAdded:
			case ShipmentEventType::TrackingUpdated:
				$type = DomainEventType::ShipmentTrackingUpdated;
				break;
			case ShipmentEventType::EtaUpdated:
				$type = DomainEventType::ShipmentEstimateUpdated;
				break;
			default:
				return null;
		}

		return new DomainEvent( $type, EventCollector::source_key( self::SOURCE, $id ), 'shipment:' . $shipment->id, $id, (string) $row['event_at'], $data );
	}
}
