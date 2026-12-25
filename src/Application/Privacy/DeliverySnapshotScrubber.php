<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Privacy;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Domain\CustomerContext\DeliveryAddress;

/**
 * Takes the customer's address, contact and place out of an order line's delivery record. The rest of
 * the record (option, price, estimate, quantity) stays and is still readable.
 */
final class DeliverySnapshotScrubber {

	/** @return string|null The record without customer details, or null when it can't be read and must go whole. */
	public static function scrub( string $raw ): ?string {
		try {
			// Objects, not arrays: an empty object must not come back as an empty list.
			$record = json_decode( $raw, false, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING );
			if ( ! $record instanceof \stdClass ) {
				return null;
			}
			// Records of versions 3 and 4 must keep every member in its shape, so theirs are emptied, not removed.
			$strict = in_array( (string) ( $record->snapshot_version ?? '' ), [ OrderDeliverySnapshot::VERSION_V3, OrderDeliverySnapshot::VERSION_V4 ], true );
			$empty  = DeliveryAddress::fromInput( [] );
			foreach ( [
				[ 'matching_location', 'matching_identity', $empty->matching->identity() ],
				[ 'delivery_address', 'delivery_location_identity', $empty->identity() ],
			] as [ $details, $hash, $empty_hash ] ) {
				if ( property_exists( $record, $details ) ) {
					$record->$details = $strict ? self::blank( $record->$details ) : null;
				}
				if ( property_exists( $record, $hash ) ) {
					$record->$hash = $strict ? $empty_hash : null;
				}
			}

			return json_encode( $record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		} catch ( \JsonException ) {
			return null;
		}
	}

	private static function blank( mixed $value ): mixed {
		if ( ! $value instanceof \stdClass ) {
			return null === $value ? null : '';
		}
		foreach ( get_object_vars( $value ) as $name => $member ) {
			$value->$name = self::blank( $member );
		}

		return $value;
	}
}
