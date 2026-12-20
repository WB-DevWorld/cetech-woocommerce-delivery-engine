<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\Shipments;

use CetechDeliveryEngine\Application\Api\ApiRequestError;

/**
 * A validated `GET /shipments` request: an optional RFC 3339 lower bound, and either page paging
 * or a keyset cursor (not both).
 */
final class ShipmentChangeRequest {

	public const DEFAULT_PER_PAGE = 20;

	public const MAX_PER_PAGE = 100;

	private function __construct(
		public readonly ?string $since,
		public readonly ?ShipmentChangeCursor $cursor,
		public readonly int $page,
		public readonly int $per_page
	) {
	}

	/**
	 * @throws ApiRequestError
	 */
	public static function from_input( ?string $changed_since, ?string $cursor, int $page = 1, int $per_page = self::DEFAULT_PER_PAGE ): self {
		if ( $page < 1 || $per_page < 1 || $per_page > self::MAX_PER_PAGE ) {
			throw new ApiRequestError( ApiRequestError::INVALID_PAGING );
		}
		$since = null;
		if ( null !== $changed_since && '' !== $changed_since ) {
			$since = self::utc( $changed_since );
		}
		$after = null;
		if ( null !== $cursor && '' !== $cursor ) {
			if ( $page > 1 ) {
				throw new ApiRequestError( ApiRequestError::INVALID_PAGING );
			}
			$after = ShipmentChangeCursor::decode( $cursor );
		}

		return new self( $since, $after, $page, $per_page );
	}

	/**
	 * RFC 3339 date-time with an explicit offset (`Z` or `±hh:mm`), optional fraction; converted to
	 * the UTC second it falls in. A time without an offset is refused rather than guessed.
	 *
	 * @throws ApiRequestError
	 */
	public static function utc( string $value ): string {
		$value = strtoupper( trim( $value ) );
		if ( strlen( $value ) > 40 || 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,6})?(Z|[+-][0-9]{2}:[0-9]{2})\z/', $value, $parts ) ) {
			throw new ApiRequestError( ApiRequestError::INVALID_CHANGED_SINCE );
		}
		$format = '' === ( $parts[1] ?? '' ) ? 'Y-m-d\TH:i:sP' : 'Y-m-d\TH:i:s.uP';
		$time   = \DateTimeImmutable::createFromFormat( '!' . $format, $value );
		$errors = \DateTimeImmutable::getLastErrors();
		if ( false === $time || ( false !== $errors && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) ) {
			throw new ApiRequestError( ApiRequestError::INVALID_CHANGED_SINCE );
		}
		// Reject rolled-over values such as 2026-02-30 by comparing the calendar date back.
		if ( substr( $value, 0, 19 ) !== $time->format( 'Y-m-d\TH:i:s' ) ) {
			throw new ApiRequestError( ApiRequestError::INVALID_CHANGED_SINCE );
		}

		return $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
