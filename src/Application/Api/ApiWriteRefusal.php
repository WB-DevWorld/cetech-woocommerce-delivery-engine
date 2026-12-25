<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api;

/**
 * A write the API refuses, always before anything was changed. It carries a stable machine code and
 * public facts only; the REST layer adds the translated message and the HTTP status (DE-API-010).
 */
final class ApiWriteRefusal extends \RuntimeException {

	public const INVALID_IDEMPOTENCY_KEY = 'cetech_de_rest_invalid_idempotency_key';

	public const IDEMPOTENCY_KEY_REUSED = 'cetech_de_rest_idempotency_key_reused';

	public const REQUEST_IN_PROGRESS = 'cetech_de_rest_request_in_progress';

	public const SHIPMENTS_DISABLED = 'cetech_de_rest_shipments_disabled';

	public const SHIPMENT_NOT_FOUND = 'cetech_de_rest_shipment_not_found';

	public const ORDER_NOT_FOUND = 'cetech_de_rest_order_not_found';

	public const INVALID_STATUS = 'cetech_de_rest_invalid_status';

	public const INVALID_OCCURRED_AT = 'cetech_de_rest_invalid_occurred_at';

	public const REASON_REQUIRED = 'cetech_de_rest_reason_required';

	public const STATUS_CONFLICT = 'cetech_de_rest_status_conflict';

	public const STATUS_CHANGE_NOT_ALLOWED = 'cetech_de_rest_status_change_not_allowed';

	public const INVALID_TRACKING = 'cetech_de_rest_invalid_tracking';

	public const TRACKING_CONFLICT = 'cetech_de_rest_tracking_conflict';

	public const PICKUP_HAS_NO_TRACKING = 'cetech_de_rest_pickup_has_no_tracking';

	public const NOT_PAY_ON_DELIVERY = 'cetech_de_rest_not_pay_on_delivery';

	public const ORDER_NOT_ELIGIBLE = 'cetech_de_rest_order_not_eligible';

	public const NO_DELIVERY_RECORD = 'cetech_de_rest_no_delivery_record';

	public const STAFF_CREATION_REQUIRED = 'cetech_de_rest_staff_creation_required';

	public const DELIVERY_FEE_NOT_AGREED = 'cetech_de_rest_delivery_fee_not_agreed';

	/** @var list<string> */
	public const CODES = [
		self::INVALID_IDEMPOTENCY_KEY,
		self::IDEMPOTENCY_KEY_REUSED,
		self::REQUEST_IN_PROGRESS,
		self::SHIPMENTS_DISABLED,
		self::SHIPMENT_NOT_FOUND,
		self::ORDER_NOT_FOUND,
		self::INVALID_STATUS,
		self::INVALID_OCCURRED_AT,
		self::REASON_REQUIRED,
		self::STATUS_CONFLICT,
		self::STATUS_CHANGE_NOT_ALLOWED,
		self::INVALID_TRACKING,
		self::TRACKING_CONFLICT,
		self::PICKUP_HAS_NO_TRACKING,
		self::NOT_PAY_ON_DELIVERY,
		self::ORDER_NOT_ELIGIBLE,
		self::NO_DELIVERY_RECORD,
		self::STAFF_CREATION_REQUIRED,
		self::DELIVERY_FEE_NOT_AGREED,
	];

	/**
	 * @param array<string, int|string|null> $facts Public facts for `data`, for example `current_status`.
	 */
	public function __construct( public readonly string $error_code, public readonly array $facts = [] ) {
		if ( ! in_array( $error_code, self::CODES, true ) ) {
			throw new \LogicException( 'Unknown API write refusal code.' );
		}
		parent::__construct( $error_code );
	}
}
