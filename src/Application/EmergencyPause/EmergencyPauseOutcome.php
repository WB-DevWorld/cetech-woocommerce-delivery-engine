<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\EmergencyPause;

/** The result of one staff action on the pause. Codes only; the screen chooses the words. */
final readonly class EmergencyPauseOutcome {

	public const STATUSES = [ 'saved', 'unchanged', 'conflict', 'invalid', 'refused', 'not_authorized', 'writer_disabled', 'unavailable' ];

	private function __construct(
		public string $status,
		public string $code,
		public ?EmergencyPauseSnapshot $snapshot = null
	) {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			throw new \LogicException( 'Unknown emergency pause outcome.' );
		}
	}

	public static function saved( string $action, EmergencyPauseSnapshot $snapshot ): self {
		return new self( 'saved', $action, $snapshot );
	}

	public static function unchanged( EmergencyPauseSnapshot $snapshot ): self {
		return new self( 'unchanged', 'unchanged', $snapshot );
	}

	public static function conflict( ?EmergencyPauseSnapshot $snapshot ): self {
		return new self( 'conflict', 'stale_revision', $snapshot );
	}

	public static function invalid( string $code ): self {
		return new self( 'invalid', $code );
	}

	public static function refused( string $code, ?EmergencyPauseSnapshot $snapshot = null ): self {
		return new self( 'refused', $code, $snapshot );
	}

	public static function not_authorized(): self {
		return new self( 'not_authorized', 'not_authorized' );
	}

	public static function writer_disabled(): self {
		return new self( 'writer_disabled', 'writer_disabled' );
	}

	public static function unavailable(): self {
		return new self( 'unavailable', 'outcome_unknown' );
	}

	public function saved_change(): bool {
		return 'saved' === $this->status;
	}
}
