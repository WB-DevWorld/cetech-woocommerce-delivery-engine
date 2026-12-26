<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use WC_Order;

/**
 * Customer shipment cards for My Account and the delivery status page. Loads only the requested
 * order. Only the delivery status page asks for the history.
 */
final class CustomerShipmentQuery {

	public const MAX_NAMED_ITEMS = 4;

	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly ShipmentRepositoryInterface $shipments
	) {
	}

	/**
	 * @return list<CustomerShipmentCard>
	 */
	public function cards_for_order( WC_Order $order, bool $with_steps = false ): array {
		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			return [];
		}

		$order_id = (int) $order->get_id();

		if ( $order_id <= 0 ) {
			return [];
		}

		$shipments = $this->shipments->findByOrderId( $order_id );
		$cards     = [];

		foreach ( $shipments as $shipment ) {
			$cards[] = $this->card_for_shipment( $shipment, $with_steps );
		}

		return $cards;
	}

	/**
	 * Order item ids already represented by a delivery shipment card. Pickup items stay in the
	 * order's delivery details, because only those show the pickup address and preparation time.
	 *
	 * @return array<int, true>
	 */
	public function covered_order_item_ids( int $order_id ): array {
		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) || $order_id <= 0 ) {
			return [];
		}

		$covered = [];

		foreach ( $this->shipments->findByOrderId( $order_id ) as $shipment ) {
			if ( $shipment->isPickup() ) {
				continue;
			}

			foreach ( $this->shipments->findItems( $shipment->id ) as $item ) {
				$covered[ $item->order_item_id ] = true;
			}
		}

		return $covered;
	}

	private function card_for_shipment( Shipment $shipment, bool $with_steps ): CustomerShipmentCard {
		$items  = $this->shipments->findItems( $shipment->id );
		$events = $with_steps ? $this->shipments->findEvents( $shipment->id ) : [];

		return new CustomerShipmentCard(
			$this->reference( $shipment ),
			$this->delivery_option_label( $shipment ),
			$with_steps ? $this->step_label( $shipment, $shipment->status ) : StationDeliveryOptions::status_label( $shipment ),
			$this->eta_text( $shipment ),
			$this->eta_was_updated( $shipment ),
			count( $items ),
			$this->item_rows( $items ),
			$this->nullable( $shipment->tracking_carrier_display ),
			$this->nullable( $shipment->tracking_number ),
			$this->safe_tracking_url( $shipment->tracking_url ),
			$this->dispatch_display( $shipment->dispatch_at ),
			$this->nullable( $shipment->public_note ),
			$shipment->isPickup(),
			$this->status_help( $shipment ),
			$this->steps( $shipment, $events ),
			ShipmentStatus::ReadyForCollection === $shipment->status ? CollectionHold::last_day( $events ) : '',
			StationDeliveryOptions::serves( $shipment )
		);
	}

	/**
	 * The recorded steps, newest first. A step that staff corrected is left out, because it did not
	 * happen. Reasons and staff notes are never read here.
	 *
	 * @param list<ShipmentEvent> $events Oldest first.
	 * @return list<array{label: string, when: string}>
	 */
	private function steps( Shipment $shipment, array $events ): array {
		$steps = [];

		foreach ( $events as $event ) {
			$status = match ( true ) {
				$event->event_type->is( ShipmentEventType::Created ) => $event->to_status ?? ShipmentStatus::AwaitingFulfilment,
				$event->event_type->is( ShipmentEventType::StatusChanged ) => $event->to_status,
				default => null,
			};

			if ( null === $status ) {
				continue;
			}

			$last = array_key_last( $steps );

			if ( null !== $last && ShipmentStatusService::CORRECTION_MARKER === $event->public_note && $steps[ $last ]['status'] === $event->from_status ) {
				unset( $steps[ $last ] );
				$last = array_key_last( $steps );
			}

			if ( null === $last || $steps[ $last ]['status'] !== $status ) {
				$steps[] = [
					'status' => $status,
					// Staff may record a delivery later than it happened.
					'at'     => ShipmentStatus::Delivered === $status ? ( $shipment->delivered_at ?? $event->event_at ) : $event->event_at,
				];
			}
		}

		return array_map(
			fn ( array $step ): array => [
				'label' => $this->step_label( $shipment, $step['status'] ),
				'when'  => ShipmentDispatchDate::to_display_with_time( $step['at'] ),
			],
			array_reverse( $steps )
		);
	}

	private function step_label( Shipment $shipment, ShipmentStatus $status ): string {
		return match ( $status ) {
			ShipmentStatus::AwaitingFulfilment => __( 'Order received', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Processing => __( 'Being prepared', 'cetech-woocommerce-delivery-engine' ),
			default => StationDeliveryOptions::status_label( $shipment, $status ),
		};
	}

	/**
	 * What the recorded status means for the customer now. It never promises a later step.
	 */
	private function status_help( Shipment $shipment ): string {
		return match ( $shipment->status ) {
			ShipmentStatus::AwaitingFulfilment, ShipmentStatus::Processing => $shipment->isPickup()
				? __( 'Not ready yet. Please wait until this says “Ready for collection” before you come.', 'cetech-woocommerce-delivery-engine' )
				: '',
			ShipmentStatus::InTransit => StationDeliveryOptions::serves( $shipment ) ? __( 'The station has your items.', 'cetech-woocommerce-delivery-engine' ) : '',
			ShipmentStatus::OutForDelivery => StationDeliveryOptions::serves( $shipment ) ? __( 'Your items are on the way to the station.', 'cetech-woocommerce-delivery-engine' ) : __( 'Your items are on the way to you.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::FailedAttempt => __( 'We could not complete the delivery. Contact us to arrange another attempt.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReturnedToStore => __( 'Your items are back at our store. Contact us to agree what happens next.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReadyForCollection => __( 'Your items are set aside for you to collect.', 'cetech-woocommerce-delivery-engine' ),
			default => '',
		};
	}

	private function reference( Shipment $shipment ): string {
		$number = trim( $shipment->shipment_number );

		if ( '' !== $number ) {
			return $number;
		}

		return sprintf( 'SHP-%06d', max( 0, $shipment->id ) );
	}

	private function delivery_option_label( Shipment $shipment ): string {
		$label = trim( (string) $shipment->delivery_offer_public_label );

		if ( $shipment->isPickup() ) {
			return $label;
		}

		return '' !== $label ? $label : __( 'Delivery option unavailable', 'cetech-woocommerce-delivery-engine' );
	}

	private function eta_was_updated( Shipment $shipment ): bool {
		$original = trim( (string) $shipment->eta_original );
		$current  = trim( (string) $shipment->eta_current );

		return '' !== $original && '' !== $current && $original !== $current;
	}

	private function eta_text( Shipment $shipment ): string {
		$original = trim( (string) $shipment->eta_original );
		$current  = trim( (string) $shipment->eta_current );
		$label    = '';

		if ( $this->eta_was_updated( $shipment ) ) {
			$label = $current;
		} elseif ( '' !== $current ) {
			$label = $current;
		} elseif ( '' !== $original ) {
			$label = $original;
		}

		if ( '' === $label ) {
			return '';
		}

		if ( preg_match( '/^Estimated\s+/iu', $label ) ) {
			return trim( (string) preg_replace( '/^Estimated\s+/iu', '', $label ) );
		}

		return $label;
	}

	/**
	 * @param list<ShipmentItem> $items
	 * @return list<array{name: string, quantity: int}>
	 */
	private function item_rows( array $items ): array {
		$rows = [];

		foreach ( $items as $item ) {
			$name = trim( $item->product_name_snapshot );

			if ( '' === $name ) {
				$name = __( 'Item', 'cetech-woocommerce-delivery-engine' );
			}

			$rows[] = [
				'name'     => $name,
				'quantity' => $item->quantity,
			];
		}

		return $rows;
	}

	private function safe_tracking_url( ?string $url ): ?string {
		try {
			return TrackingUrl::normalize( (string) $url );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	private function dispatch_display( ?string $dispatch_at ): ?string {
		$display = ShipmentDispatchDate::to_display( $dispatch_at );

		return '' === $display ? null : $display;
	}

	private function nullable( ?string $value ): ?string {
		$value = trim( (string) $value );

		return '' === $value ? null : $value;
	}
}
