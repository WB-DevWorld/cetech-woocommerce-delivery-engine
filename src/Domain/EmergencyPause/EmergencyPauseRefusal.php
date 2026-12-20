<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\EmergencyPause;

/** A transition the current pause state does not allow. */
final class EmergencyPauseRefusal extends \DomainException {

	public const CODES = [ 'already_paused', 'not_paused', 'not_expired', 'revision_exhausted' ];

	public function __construct( public readonly string $reason_code ) {
		if ( ! in_array( $reason_code, self::CODES, true ) ) {
			throw new \LogicException( 'Unknown emergency pause refusal code.' );
		}
		parent::__construct( 'Emergency pause transition refused: ' . $reason_code );
	}
}
