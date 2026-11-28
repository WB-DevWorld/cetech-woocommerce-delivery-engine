<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

use CetechDeliveryEngine\Application\Api\ApiRequestError;

/**
 * The structured errors of `cetech-de/v1` (DE-API-010): stable machine codes, a message translated
 * here at the presentation boundary, and `data.status`. RestResponseDecorator adds
 * `data.request_id` to every error in the namespace, including WordPress's own.
 */
final class RestErrors {

	public const UNAUTHENTICATED = 'cetech_de_rest_unauthenticated';

	public const FORBIDDEN = 'cetech_de_rest_forbidden';

	public const ORDER_NOT_FOUND = 'cetech_de_rest_order_not_found';

	public const SHIPMENT_NOT_FOUND = 'cetech_de_rest_shipment_not_found';

	public const RATE_LIMITED = 'cetech_de_rest_rate_limited';

	public const UNAVAILABLE = 'cetech_de_rest_unavailable';

	/** @var list<string> Every code this namespace issues itself, for the OpenAPI document. */
	public const CODES = [
		self::UNAUTHENTICATED,
		self::FORBIDDEN,
		self::ORDER_NOT_FOUND,
		self::SHIPMENT_NOT_FOUND,
		self::RATE_LIMITED,
		self::UNAVAILABLE,
		ApiRequestError::INVALID_CHANGED_SINCE,
		ApiRequestError::INVALID_CURSOR,
		ApiRequestError::INVALID_PAGING,
	];

	private function __construct() {
	}

	public static function unauthenticated(): \WP_Error {
		return self::error( self::UNAUTHENTICATED, __( 'Sign in with an account that may read delivery records.', 'cetech-woocommerce-delivery-engine' ), 401 );
	}

	public static function forbidden(): \WP_Error {
		return self::error( self::FORBIDDEN, __( 'This account may not read delivery records.', 'cetech-woocommerce-delivery-engine' ), 403 );
	}

	public static function order_not_found(): \WP_Error {
		return self::error( self::ORDER_NOT_FOUND, __( 'No order has this id.', 'cetech-woocommerce-delivery-engine' ), 404 );
	}

	public static function shipment_not_found(): \WP_Error {
		return self::error( self::SHIPMENT_NOT_FOUND, __( 'No shipment has this id.', 'cetech-woocommerce-delivery-engine' ), 404 );
	}

	public static function rate_limited( int $retry_after ): \WP_Error {
		return self::error(
			self::RATE_LIMITED,
			__( 'Too many requests. Please wait and try again.', 'cetech-woocommerce-delivery-engine' ),
			429,
			[ 'retry_after' => max( 1, $retry_after ) ]
		);
	}

	public static function unavailable(): \WP_Error {
		return self::error( self::UNAVAILABLE, __( 'Delivery records cannot be read right now.', 'cetech-woocommerce-delivery-engine' ), 500 );
	}

	public static function invalid( ApiRequestError $error ): \WP_Error {
		$message = match ( $error->error_code ) {
			ApiRequestError::INVALID_CHANGED_SINCE => __( 'changed_since must be an RFC 3339 date-time with a time zone offset, for example 2026-11-28T09:30:00Z.', 'cetech-woocommerce-delivery-engine' ),
			ApiRequestError::INVALID_CURSOR        => __( 'The cursor is not one this API issued. Start again without a cursor.', 'cetech-woocommerce-delivery-engine' ),
			default                                => __( 'Use page and per_page from 1 to 100, and do not combine a cursor with a page above 1.', 'cetech-woocommerce-delivery-engine' ),
		};

		return self::error( $error->error_code, $message, 400 );
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	private static function error( string $code, string $message, int $status, array $extra = [] ): \WP_Error {
		return new \WP_Error( $code, $message, array_merge( [ 'status' => $status ], $extra ) );
	}
}
