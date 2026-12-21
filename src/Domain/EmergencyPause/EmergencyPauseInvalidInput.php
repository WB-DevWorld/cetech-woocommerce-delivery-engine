<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\EmergencyPause;

/** A staff input that the pause control refuses; the code names the rule, never the value. */
final class EmergencyPauseInvalidInput extends \InvalidArgumentException {

	public const CODES = [
		'reason_required',
		'reason_too_short',
		'reason_too_long',
		'reason_too_large',
		'reason_not_plain_text',
		'end_time_invalid',
		'end_time_past',
		'state_too_large',
	];

	public function __construct( public readonly string $field_code ) {
		if ( ! in_array( $field_code, self::CODES, true ) ) {
			throw new \LogicException( 'Unknown emergency pause input code.' );
		}
		parent::__construct( 'Invalid emergency pause input: ' . $field_code );
	}
}
