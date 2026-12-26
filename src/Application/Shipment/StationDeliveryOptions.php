<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;

/**
 * The Delivery Options that end at a bus or parcel station, not at the customer's address.
 * Staff tick this on the Delivery Option. None is ticked to begin with.
 *
 * It changes only what staff and customers read and which step is offered next. It changes no price,
 * no address and no allowed status, and it is never guessed from the option's name.
 */
final class StationDeliveryOptions {

	public const OPTION = 'cetech_de_station_options';

	private const MAX = 200;

	/** @return list<int> Delivery Option ids. */
	public static function ids(): array {
		return self::clean( get_option( self::OPTION, [] ) );
	}

	public static function includes( ?int $delivery_option_id ): bool {
		return null !== $delivery_option_id && in_array( $delivery_option_id, self::ids(), true );
	}

	public static function serves( Shipment $shipment ): bool {
		return ! $shipment->isPickup() && self::includes( $shipment->delivery_offer_id );
	}

	/** True when it is saved, also when it was so already. */
	public static function set( int $delivery_option_id, bool $station ): bool {
		if ( $station !== self::includes( $delivery_option_id ) ) {
			$others = array_diff( self::ids(), [ $delivery_option_id ] );
			update_option( self::OPTION, self::clean( $station ? [ ...$others, $delivery_option_id ] : $others ), false );
		}

		return $station === self::includes( $delivery_option_id );
	}

	/** What the status is called for this shipment. The recorded status itself stays the same. */
	public static function status_label( Shipment $shipment, ?ShipmentStatus $status = null ): string {
		$status ??= $shipment->status;

		return match ( self::serves( $shipment ) ? $status : null ) {
			ShipmentStatus::InTransit      => __( 'With the station', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::OutForDelivery => __( 'On the way to the station', 'cetech-woocommerce-delivery-engine' ),
			default                        => $status->label(),
		};
	}

	/** @return list<int> */
	private static function clean( mixed $ids ): array {
		$ids = array_filter( array_map( 'intval', array_filter( is_array( $ids ) ? $ids : [], 'is_numeric' ) ), static fn ( int $id ): bool => $id > 0 );
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );

		return array_slice( $ids, 0, self::MAX );
	}
}
