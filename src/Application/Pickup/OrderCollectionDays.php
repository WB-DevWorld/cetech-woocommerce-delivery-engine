<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Pickup;

use CetechDeliveryEngine\Domain\Pickup\PickupCollectionDay;

/**
 * The planned collection days written on a placed order, keyed by Pickup Location id.
 *
 * Customer and staff order views read only this copy, so later changes to a location's hours never
 * move a day an order was given. Once the order gives its days back (cancelled, refunded, failed)
 * they stay on record but are no longer shown.
 */
final class OrderCollectionDays {

	public const META_KEY = '_cetech_de_pickup_collection';

	private const FORMAT = 1;

	/** @param array<int, PickupCollectionDay> $days */
	public static function write( \WC_Order $order, array $days, bool $held = true ): void {
		$order->update_meta_data(
			self::META_KEY,
			(string) wp_json_encode( [ 'format' => self::FORMAT, 'held' => $held, 'locations' => array_map( static fn ( PickupCollectionDay $day ): array => $day->to_array(), $days ) ] )
		);
		$order->save();
	}

	public static function has( \WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( self::META_KEY, true );
	}

	/** @return array<int, PickupCollectionDay> Empty when the order holds none or the value cannot be read. */
	public static function read( \WC_Order $order, bool $also_released = false ): array {
		$data = json_decode( (string) $order->get_meta( self::META_KEY, true ), true );
		if ( ! is_array( $data ) || self::FORMAT !== ( $data['format'] ?? null ) || ! is_array( $data['locations'] ?? null ) || ( ! $also_released && true !== ( $data['held'] ?? null ) ) ) {
			return [];
		}

		return array_filter( array_map( static fn ( mixed $day ): ?PickupCollectionDay => is_array( $day ) ? PickupCollectionDay::from_array( $day ) : null, $data['locations'] ) );
	}
}
