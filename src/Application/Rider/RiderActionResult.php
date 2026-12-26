<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Rider;

/** The outcome of one tap on the rider page, as a code. The page has the words. */
enum RiderActionResult: string {

	case Started        = 'started';
	case Delivered      = 'delivered';
	case AtStation      = 'at_station';
	case Failed         = 'failed';
	case NotYours       = 'not_yours';
	case NotPossible    = 'not_possible';
	case AskShop        = 'ask_shop';
	case AmountMissing  = 'amount_missing';
	case AmountTooHigh  = 'amount_too_high';
	case AmountChanged  = 'amount_changed';
	case ReasonMissing  = 'reason_missing';
	case NotSaved       = 'not_saved';

	public function ok(): bool {
		return in_array( $this, [ self::Started, self::Delivered, self::AtStation, self::Failed ], true );
	}
}
