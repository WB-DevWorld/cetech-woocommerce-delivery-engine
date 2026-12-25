<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\FeeAfterOrder;

/** A step that is not possible now. The code is for the program; each screen has its own words for it. */
final class FeeArrangementRefused extends \DomainException {

	public const WRONG_STEP    = 'wrong_step';
	public const OFFER_CHANGED = 'offer_changed';
	public const OFFER_ENDED   = 'offer_ended';
	public const BAD_AMOUNT    = 'bad_amount';
	public const NO_PLACE      = 'no_place';
	public const NOT_ALLOWED   = 'not_allowed';
	public const ALREADY_PAID  = 'already_paid';
	public const BUSY          = 'busy';
	public const NOT_FOUND     = 'not_found';
	public const FAILED        = 'failed';

	public function __construct( public readonly string $reason ) {
		parent::__construct( $reason );
	}
}
