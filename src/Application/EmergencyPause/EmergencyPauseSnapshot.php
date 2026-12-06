<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\EmergencyPause;

use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;

/**
 * One observation of the pause state.
 *
 * `stored` is the exact database value (the compare-and-swap precondition). When an end time has
 * passed but the automatic resume could not be recorded yet, `persisted` is false and
 * `effective_json` holds the open state that checkout admission uses meanwhile.
 */
final readonly class EmergencyPauseSnapshot {

	public function __construct(
		public EmergencyPauseRecord $record,
		public ?string $stored,
		public int $row_id,
		public bool $persisted = true,
		public ?string $effective_json = null
	) {}

	public static function absent( int $site ): self {
		return new self( EmergencyPauseRecord::absent( $site ), null, 0 );
	}

	public static function stored( int $site, EmergencyPauseStoredRow $row ): self {
		return new self( EmergencyPauseRecord::from_stored( $site, $row->value ), $row->value, $row->option_id );
	}

	/**
	 * The state in the shape every existing checkout guard reads, at the time this snapshot
	 * was observed, so the end time is judged by the same clock as the observation.
	 */
	public function control_state( ?int $now = null ): EmergencyControlState {
		$bytes = $this->effective_json ?? $this->stored;
		if ( null === $bytes ) {
			return EmergencyControlState::absent( $this->record->site_id );
		}

		return EmergencyControlState::from_physical( $this->record->site_id, max( 1, $this->row_id ), $bytes, $now );
	}
}
