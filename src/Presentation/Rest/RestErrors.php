<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

use CetechDeliveryEngine\Application\Api\ApiRequestError;
use CetechDeliveryEngine\Application\Api\ApiWriteRefusal;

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

	public const PRODUCT_NOT_FOUND = 'cetech_de_rest_product_not_found';

	public const RATE_LIMITED = 'cetech_de_rest_rate_limited';

	public const UNAVAILABLE = 'cetech_de_rest_unavailable';

	public const WRITE_FAILED = 'cetech_de_rest_write_failed';

	public const CURRENCY_NOT_TAKEN = 'cetech_de_rest_currency_not_taken';

	/** @var list<string> Every code this namespace issues itself, for the OpenAPI document. */
	public const CODES = [
		self::UNAUTHENTICATED,
		self::FORBIDDEN,
		self::ORDER_NOT_FOUND,
		self::SHIPMENT_NOT_FOUND,
		self::PRODUCT_NOT_FOUND,
		self::RATE_LIMITED,
		self::UNAVAILABLE,
		self::WRITE_FAILED,
		self::CURRENCY_NOT_TAKEN,
		ApiRequestError::INVALID_CHANGED_SINCE,
		ApiRequestError::INVALID_CURSOR,
		ApiRequestError::INVALID_PAGING,
		ApiWriteRefusal::INVALID_IDEMPOTENCY_KEY,
		ApiWriteRefusal::IDEMPOTENCY_KEY_REUSED,
		ApiWriteRefusal::REQUEST_IN_PROGRESS,
		ApiWriteRefusal::SHIPMENTS_DISABLED,
		ApiWriteRefusal::INVALID_STATUS,
		ApiWriteRefusal::INVALID_OCCURRED_AT,
		ApiWriteRefusal::REASON_REQUIRED,
		ApiWriteRefusal::STATUS_CONFLICT,
		ApiWriteRefusal::STATUS_CHANGE_NOT_ALLOWED,
		ApiWriteRefusal::INVALID_TRACKING,
		ApiWriteRefusal::TRACKING_CONFLICT,
		ApiWriteRefusal::PICKUP_HAS_NO_TRACKING,
		ApiWriteRefusal::NOT_PAY_ON_DELIVERY,
		ApiWriteRefusal::ORDER_NOT_ELIGIBLE,
		ApiWriteRefusal::NO_DELIVERY_RECORD,
		ApiWriteRefusal::STAFF_CREATION_REQUIRED,
		ApiWriteRefusal::DELIVERY_FEE_NOT_AGREED,
	];

	private function __construct() {
	}

	public static function unauthenticated(): \WP_Error {
		return self::error( self::UNAUTHENTICATED, __( 'Sign in with an account that may read delivery records.', 'cetech-woocommerce-delivery-engine' ), 401 );
	}

	public static function forbidden(): \WP_Error {
		return self::error( self::FORBIDDEN, __( 'This account may not read delivery records.', 'cetech-woocommerce-delivery-engine' ), 403 );
	}

	public static function write_forbidden(): \WP_Error {
		return self::error( self::FORBIDDEN, __( 'This account may not change shipments.', 'cetech-woocommerce-delivery-engine' ), 403 );
	}

	public static function fees_forbidden(): \WP_Error {
		return self::error( self::FORBIDDEN, __( 'This account may not read or change the fees of products.', 'cetech-woocommerce-delivery-engine' ), 403 );
	}

	/** Nothing was changed. */
	public static function currency_not_taken(): \WP_Error {
		return self::error( self::CURRENCY_NOT_TAKEN, __( 'This shop has no rate for that currency. Nothing was saved.', 'cetech-woocommerce-delivery-engine' ), 400 );
	}

	/** The write may or may not have happened: the caller repeats it with the same key. */
	public static function write_failed(): \WP_Error {
		return self::error( self::WRITE_FAILED, __( 'The change could not be confirmed. Send the same request again with the same Idempotency-Key.', 'cetech-woocommerce-delivery-engine' ), 500 );
	}

	/** Nothing was changed. */
	public static function refused( ApiWriteRefusal $refusal ): \WP_Error {
		[ $status, $message ] = match ( $refusal->error_code ) {
			ApiWriteRefusal::INVALID_IDEMPOTENCY_KEY   => [ 400, __( 'Send an Idempotency-Key header of 8 to 128 letters, digits or . _ : - characters, starting with a letter or digit.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::IDEMPOTENCY_KEY_REUSED    => [ 422, __( 'This Idempotency-Key was already used for a different request. Use a new key.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::REQUEST_IN_PROGRESS       => [ 409, __( 'The first request with this Idempotency-Key is still running. Try again shortly with the same key.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::SHIPMENTS_DISABLED        => [ 409, __( 'Shipment records are switched off on this shop.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::SHIPMENT_NOT_FOUND        => [ 404, __( 'No shipment has this id.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::ORDER_NOT_FOUND           => [ 404, __( 'No order has this id.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::INVALID_STATUS            => [ 400, __( 'That shipment status is not recognised.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::INVALID_OCCURRED_AT       => [ 400, __( 'Send occurred_at only with the status dispatched or delivered, as a date-time with a time zone offset such as 2026-11-28T09:30:00Z. It cannot be in the future or more than 30 days ago.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::REASON_REQUIRED           => [ 400, __( 'This status change needs a reason.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::STATUS_CONFLICT           => [ 409, __( 'The shipment no longer has the expected status. Read it again before changing it.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::STATUS_CHANGE_NOT_ALLOWED => [ 409, __( 'The shipment cannot move from its current status to that one.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::INVALID_TRACKING          => [ 400, __( 'Send a carrier, tracking number or tracking link. The link must be a full web address that starts with http or https, and none of them may be too long.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::TRACKING_CONFLICT         => [ 409, __( 'The tracking details are no longer the expected ones. Read the shipment again before changing them.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::PICKUP_HAS_NO_TRACKING    => [ 409, __( 'A store pickup has no carrier or tracking details.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::NOT_PAY_ON_DELIVERY       => [ 409, __( 'This is not a pay-on-delivery order. Shipments of prepaid orders are created when payment completes.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::ORDER_NOT_ELIGIBLE        => [ 409, __( 'Shipments cannot be created for an order in this status.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::NO_DELIVERY_RECORD        => [ 409, __( 'This order has no usable delivery record to create shipments from.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::STAFF_CREATION_REQUIRED   => [ 409, __( 'The shipments of this order must be created by staff in WordPress.', 'cetech-woocommerce-delivery-engine' ) ],
			ApiWriteRefusal::DELIVERY_FEE_NOT_AGREED   => [ 409, __( 'The customer has not agreed to the delivery fee yet.', 'cetech-woocommerce-delivery-engine' ) ],
		};

		return self::error( $refusal->error_code, $message, $status, $refusal->facts );
	}

	public static function order_not_found(): \WP_Error {
		return self::error( self::ORDER_NOT_FOUND, __( 'No order has this id.', 'cetech-woocommerce-delivery-engine' ), 404 );
	}

	public static function shipment_not_found(): \WP_Error {
		return self::error( self::SHIPMENT_NOT_FOUND, __( 'No shipment has this id.', 'cetech-woocommerce-delivery-engine' ), 404 );
	}

	public static function product_not_found(): \WP_Error {
		return self::error( self::PRODUCT_NOT_FOUND, __( 'No product has this id, or the variation is not one of this product.', 'cetech-woocommerce-delivery-engine' ), 404 );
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
