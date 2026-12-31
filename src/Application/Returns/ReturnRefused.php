<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Returns;

/** Why a step was not taken. Nothing was saved. */
final class ReturnRefused extends \DomainException {

	public const NOT_FOUND       = 'not_found';
	public const NOT_SENT_YET    = 'not_sent_yet';
	public const NO_ITEMS        = 'no_items';
	public const TOO_MANY        = 'too_many';
	public const INCOMPLETE      = 'incomplete';
	public const CHANGED         = 'changed';
	public const NOT_POSSIBLE    = 'not_possible';
	public const REFUND_REQUIRED = 'refund_required';
	public const REFUND_AMOUNT   = 'refund_amount';
	public const REFUND_FAILED   = 'refund_failed';
	/** The money part is done, the return is not. */
	public const REFUND_NOT_LINKED = 'refund_not_linked';
	public const NEEDS_MESSAGE   = 'needs_message';

	/** @param string $detail What WooCommerce or the payment method said. */
	public function __construct( public readonly string $reason, public readonly string $detail = '' ) {
		parent::__construct( 'Return refused: ' . $reason );
	}
}
