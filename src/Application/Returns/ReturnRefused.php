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

	public function __construct( public readonly string $reason ) {
		parent::__construct( 'Return refused: ' . $reason );
	}
}
