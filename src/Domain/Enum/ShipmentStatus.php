<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Enum;

/**
 * Stable shipment status machine codes.
 *
 * Persist and compare these values only. Translated labels are presentation.
 *
 * Each status states one recorded fact and nothing beyond it: paid is not ready, ready is not
 * collected, dispatched is not delivered. The store-pickup statuses apply only to pickup records.
 */
enum ShipmentStatus: string {

	case AwaitingFulfilment = 'awaiting_fulfilment';
	case Processing         = 'processing';
	case Dispatched         = 'dispatched';
	case InTransit          = 'in_transit';
	case Delayed            = 'delayed';
	case Delivered          = 'delivered';
	case Cancelled          = 'cancelled';
	case OutForDelivery     = 'out_for_delivery';
	case FailedAttempt      = 'failed_attempt';
	case ReturnedToStore    = 'returned_to_store';
	case ReadyForCollection = 'ready_for_collection';
	case Collected          = 'collected';

	/**
	 * @return list<string>
	 */
	public static function values(): array {
		return array_map(
			static fn ( self $status ): string => $status->value,
			self::cases()
		);
	}

	public static function tryFromMachineCode( string $code ): ?self {
		return self::tryFrom( $code );
	}

	/**
	 * Whether a record with this fulfilment choice can hold this status. A pickup is never
	 * dispatched or delivered, and a delivery is never ready for collection or collected.
	 * Any choice other than store pickup, including the empty one of old rows, is a delivery.
	 */
	public function applies_to( string $fulfilment_choice ): bool {
		return match ( $this ) {
			self::AwaitingFulfilment, self::Processing, self::Delayed, self::Cancelled => true,
			self::ReadyForCollection, self::Collected => FulfilmentChoice::StorePickup->value === $fulfilment_choice,
			self::Dispatched, self::InTransit, self::OutForDelivery, self::FailedAttempt, self::ReturnedToStore, self::Delivered => FulfilmentChoice::StorePickup->value !== $fulfilment_choice,
		};
	}

	/**
	 * Presentation label only. Never persist or compare this string.
	 */
	public function label(): string {
		return match ( $this ) {
			self::AwaitingFulfilment => __( 'Awaiting fulfilment', 'cetech-woocommerce-delivery-engine' ),
			self::Processing         => __( 'Processing', 'cetech-woocommerce-delivery-engine' ),
			self::Dispatched         => __( 'Dispatched', 'cetech-woocommerce-delivery-engine' ),
			self::InTransit          => __( 'In transit', 'cetech-woocommerce-delivery-engine' ),
			self::Delayed            => __( 'Delayed', 'cetech-woocommerce-delivery-engine' ),
			self::Delivered          => __( 'Delivered', 'cetech-woocommerce-delivery-engine' ),
			self::Cancelled          => __( 'Cancelled', 'cetech-woocommerce-delivery-engine' ),
			self::OutForDelivery     => __( 'Out for delivery', 'cetech-woocommerce-delivery-engine' ),
			self::FailedAttempt      => __( 'Delivery attempt failed', 'cetech-woocommerce-delivery-engine' ),
			self::ReturnedToStore    => __( 'Returned to store', 'cetech-woocommerce-delivery-engine' ),
			self::ReadyForCollection => __( 'Ready for collection', 'cetech-woocommerce-delivery-engine' ),
			self::Collected          => __( 'Collected', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
