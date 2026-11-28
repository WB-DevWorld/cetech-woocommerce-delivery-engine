<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\Shipments;

use CetechDeliveryEngine\Application\Api\ApiRequestError;

/**
 * The keyset position after the last shipment of a page: its `updated_at` (UTC) and id.
 *
 * Opaque to readers (base64url), but not secret: it holds only a time and a shipment id. A reader
 * passes it back unchanged as `cursor` to read the next page; a shipment changed while a reader is
 * paging moves behind the cursor and appears again later, so a repeated read is harmless.
 */
final class ShipmentChangeCursor {

	private const VERSION = '1';

	private const MAX_ENCODED_LENGTH = 128;

	public function __construct( public readonly string $updated_at, public readonly int $id ) {
		if ( $id <= 0 || ! self::is_utc_datetime( $updated_at ) ) {
			throw new \InvalidArgumentException( 'A shipment cursor needs a UTC time and a positive id.' );
		}
	}

	public function encode(): string {
		return rtrim( strtr( base64_encode( self::VERSION . '|' . $this->updated_at . '|' . $this->id ), '+/', '-_' ), '=' );
	}

	/**
	 * @throws ApiRequestError When the value is not a cursor this API issued.
	 */
	public static function decode( string $encoded ): self {
		if ( '' === $encoded || strlen( $encoded ) > self::MAX_ENCODED_LENGTH || 1 !== preg_match( '/\A[A-Za-z0-9_-]+\z/', $encoded ) ) {
			throw new ApiRequestError( ApiRequestError::INVALID_CURSOR );
		}
		$raw = base64_decode( strtr( $encoded, '-_', '+/' ), true );
		if ( false === $raw || 1 !== preg_match( '/\A1\|([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})\|([1-9][0-9]{0,17})\z/', $raw, $parts ) ) {
			throw new ApiRequestError( ApiRequestError::INVALID_CURSOR );
		}
		try {
			$cursor = new self( $parts[1], (int) $parts[2] );
		} catch ( \InvalidArgumentException ) {
			throw new ApiRequestError( ApiRequestError::INVALID_CURSOR );
		}
		if ( $cursor->encode() !== $encoded ) {
			throw new ApiRequestError( ApiRequestError::INVALID_CURSOR );
		}

		return $cursor;
	}

	public static function is_utc_datetime( string $value ): bool {
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );

		return false !== $time && $time->format( 'Y-m-d H:i:s' ) === $value;
	}
}
