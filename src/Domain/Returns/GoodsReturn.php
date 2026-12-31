<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Returns;

/** Goods of one shipment or pickup that come back. ("Return" itself is a reserved word in PHP.) */
final class GoodsReturn {

	public const NOTE_MAX = 1000;

	/** The way back of a request that the shop has not accepted. */
	public const NOT_AGREED = 'none';

	/**
	 * @param int              $revision      Goes up with every change, so a page that is out of date can't overwrite a newer one.
	 * @param string           $customer_note Shown to the customer.
	 * @param string           $staff_note    Never shown to the customer.
	 * @param int|null         $refund_id     The WooCommerce refund staff made for it.
	 * @param int|null         $created_by    The member of staff. Null when the customer asked for it.
	 * @param list<ReturnItem> $items
	 * @param string           $reason_key    The entry of the shop's list of reasons, which works like $reason.
	 * @param string           $method_key    The entry of the shop's list of ways back, which works like $method.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $order_id,
		public readonly int $shipment_id,
		public readonly int $revision,
		public readonly ReturnStatus $status,
		public readonly ReturnReason $reason,
		public readonly ReturnMethod $method,
		public readonly ReturnPayer $payer,
		public readonly ?ReturnOutcome $outcome,
		public readonly ?int $refund_id,
		public readonly string $customer_note,
		public readonly string $staff_note,
		public readonly ?int $created_by,
		public readonly string $created_at,
		public readonly ?string $received_at,
		public readonly ?string $closed_at,
		public readonly array $items,
		public readonly string $reason_key = '',
		public readonly string $method_key = ''
	) {
	}

	public function reference(): string {
		return 'R-' . $this->id;
	}

	public function is_from_customer(): bool {
		return null === $this->created_by;
	}

	/** The shop said no to the customer's request. */
	public function was_refused(): bool {
		return ReturnStatus::Cancelled === $this->status && self::NOT_AGREED === $this->method_key;
	}
}
