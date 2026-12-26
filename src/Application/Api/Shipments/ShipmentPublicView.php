<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\Shipments;

use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Application\Shipment\CollectionHold;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusTransitionPolicy;
use CetechDeliveryEngine\Application\Shipment\TrackingUrl;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;

/**
 * The public projection of a shipment record: an allow-list of customer-safe fields.
 *
 * Never projected: the internal group id and the idempotency key that embeds it, the offer, zone,
 * logistics-profile, supplier and origin ids, route and service level, the internal cost, the rate
 * card id and code, the public and private notes, and the Woo fulfilment id.
 */
final class ShipmentPublicView {

	public function __construct( private readonly PublicGroupReference $references ) {
	}

	/**
	 * The short form embedded in the order delivery block.
	 *
	 * @return array{id: int, shipment_number: string, status: string, status_label: string}
	 */
	public function reference( Shipment $shipment ): array {
		return [
			'id'              => $shipment->id,
			'shipment_number' => self::number( $shipment ),
			'status'          => $shipment->status->value,
			'status_label'    => $shipment->status->label(),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function summary( Shipment $shipment ): array {
		return [
			'id'                => $shipment->id,
			'shipment_number'   => self::number( $shipment ),
			'order_id'          => $shipment->order_id,
			'group_ref'         => $this->references->for_group( $shipment->order_id, $shipment->delivery_group_id ),
			'fulfilment_choice' => self::choice( $shipment->fulfilment_choice ),
			'status'            => $shipment->status->value,
			'status_label'      => $shipment->status->label(),
			// A pickup stores its location name in this column. The order delivery block carries it.
			'delivery_option'   => $shipment->isPickup() ? null : self::text( $shipment->delivery_offer_public_label ),
			'carrier'           => self::text( $shipment->tracking_carrier_display ),
			'tracking_number'   => self::text( $shipment->tracking_number ),
			'tracking_url'      => self::tracking_url( $shipment->tracking_url ),
			'estimate_text'     => self::estimate( $shipment ),
			'dispatched_at'     => self::datetime( $shipment->dispatch_at ),
			'delivered_at'      => self::datetime( $shipment->delivered_at ),
			'created_at'        => self::datetime( $shipment->created_at ),
			'updated_at'        => self::datetime( $shipment->updated_at ),
		];
	}

	/**
	 * @param list<ShipmentItem>  $items
	 * @param list<ShipmentEvent> $events Oldest first.
	 *
	 * @return array<string, mixed>
	 */
	public function detail( Shipment $shipment, array $items, array $events ): array {
		$detail               = $this->summary( $shipment );
		$detail['collect_by'] = ShipmentStatus::ReadyForCollection === $shipment->status ? CollectionHold::last_date( $events ) : null;
		$detail['next_steps'] = array_map(
			static fn ( ShipmentStatus $next ): array => [
				'status'       => $next->value,
				'status_label' => $next->label(),
				'needs_reason' => ShipmentStatusTransitionPolicy::requires_reason( $shipment->status, $next, false ),
			],
			ShipmentStatusTransitionPolicy::normal_targets( $shipment->status, $shipment->fulfilment_choice )
		);
		$detail['items']      = array_map(
			static fn ( ShipmentItem $item ): array => [
				'order_item_id' => $item->order_item_id,
				'product_id'    => $item->product_id,
				'variation_id'  => $item->variation_id,
				'quantity'      => $item->quantity,
				'name'          => self::text( $item->product_name_snapshot ),
			],
			$items
		);

		return $detail;
	}

	/** Stored shipment times are UTC `Y-m-d H:i:s`; the API speaks RFC 3339 in UTC. */
	public static function datetime( ?string $stored ): ?string {
		$stored = trim( (string) $stored );
		if ( '' === $stored ) {
			return null;
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $stored, new \DateTimeZone( 'UTC' ) );

		return false === $time || $time->format( 'Y-m-d H:i:s' ) !== $stored ? null : $time->format( 'Y-m-d\TH:i:s\Z' );
	}

	private static function number( Shipment $shipment ): string {
		$number = trim( $shipment->shipment_number );

		return '' !== $number ? $number : sprintf( 'SHP-%06d', max( 0, $shipment->id ) );
	}

	private static function choice( string $choice ): ?string {
		return in_array( $choice, [ 'delivery', 'store_pickup' ], true ) ? $choice : null;
	}

	/** The estimate customers see on View Order (CustomerShipmentQuery): current, else original. */
	private static function estimate( Shipment $shipment ): ?string {
		$current = trim( (string) $shipment->eta_current );

		return '' !== $current ? $current : self::text( $shipment->eta_original );
	}

	private static function tracking_url( ?string $url ): ?string {
		try {
			return TrackingUrl::normalize( (string) $url );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	private static function text( ?string $value ): ?string {
		$value = trim( (string) $value );

		return '' === $value ? null : $value;
	}
}
