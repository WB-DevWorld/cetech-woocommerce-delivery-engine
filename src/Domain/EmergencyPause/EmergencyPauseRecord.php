<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\EmergencyPause;

use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState;
use CetechDeliveryEngine\Domain\Operation\OperationJson;

/**
 * The checkout pause state stored in the `cetech_de_checkout_control_v1` option.
 *
 * Format 2 (Frank's decision 4) adds a free-text reason, an optional end time and who paused it.
 * The same class reads format 1 states written by the earlier control and the absent option, so
 * old states keep their meaning. Every stored state has a revision; a change always moves it by one.
 *
 * Format 2 JSON, one flat object of at most 2 KiB:
 * `{"format_version":2,"site_id":1,"state":"checkout_suspended","revision":7,"reason":"…",
 *   "ends_at":1790000000|null,"paused_by":3|null,"paused_at":1789990000|null,
 *   "changed_by":3|null,"changed_at":1789990000,"last_action":"pause"}`
 */
final readonly class EmergencyPauseRecord {

	public const FORMAT = 2;
	public const STATE_OPEN = 'enabled';
	public const STATE_PAUSED = 'checkout_suspended';
	public const ACTIONS = [ 'pause', 'update', 'resume', 'auto_resume' ];
	public const LEGACY_PAUSE_REASONS = [ 'operator_pause', 'incident_pause', 'maintenance_pause' ];

	private const FIELDS = [ 'format_version', 'site_id', 'state', 'revision', 'reason', 'ends_at', 'paused_by', 'paused_at', 'changed_by', 'changed_at', 'last_action' ];

	/**
	 * @param int $format 0 for the absent option, 1 for the earlier control, 2 for this control.
	 */
	private function __construct(
		public int $format,
		public int $site_id,
		public string $state,
		public int $revision,
		public string $reason,
		public ?string $legacy_reason_code,
		public ?int $ends_at,
		public ?int $paused_by,
		public ?int $paused_at,
		public ?int $changed_by,
		public ?int $changed_at,
		public ?string $last_action
	) {
		if ( ! self::consistent() ) {
			throw new \InvalidArgumentException( 'Emergency pause state is unavailable.' );
		}
	}

	public static function absent( int $site ): self {
		return new self( 0, $site, self::STATE_OPEN, 1, '', null, null, null, null, null, null, null );
	}

	/** Reads any stored value of the option: format 2, or format 1 through its own strict reader. */
	public static function from_stored( int $site, string $raw ): self {
		if ( self::is_current_format( $raw ) ) {
			return self::from_json( $site, $raw );
		}

		return self::from_control_state( EmergencyControlState::from_physical( $site, 1, $raw ) );
	}

	/** True only for a JSON object whose `format_version` is the integer 2. */
	public static function is_current_format( string $raw ): bool {
		if ( '' === $raw || strlen( $raw ) > EmergencyControlState::MAX_BYTES ) {
			return false;
		}
		try {
			$probe = json_decode( $raw, false, 3, JSON_THROW_ON_ERROR );
		} catch ( \Throwable ) {
			return false;
		}

		return $probe instanceof \stdClass && property_exists( $probe, 'format_version' ) && self::FORMAT === $probe->format_version;
	}

	public static function from_json( int $site, string $raw ): self {
		try {
			if ( $site < 1 || '' === $raw || strlen( $raw ) > EmergencyControlState::MAX_BYTES ) {
				throw new \InvalidArgumentException();
			}
			$data = OperationJson::exact_fields( OperationJson::decode( $raw ), self::FIELDS );
			foreach ( [ 'format_version', 'site_id', 'revision' ] as $key ) {
				if ( ! is_int( $data[ $key ] ) ) {
					throw new \InvalidArgumentException();
				}
			}
			foreach ( [ 'ends_at', 'paused_by', 'paused_at', 'changed_by', 'changed_at' ] as $key ) {
				if ( null !== $data[ $key ] && ! is_int( $data[ $key ] ) ) {
					throw new \InvalidArgumentException();
				}
			}
			if ( self::FORMAT !== $data['format_version'] || $site !== $data['site_id'] || $data['revision'] < 2
				|| ! is_string( $data['state'] ) || ! is_string( $data['reason'] ) || ! is_string( $data['last_action'] ) ) {
				throw new \InvalidArgumentException();
			}

			return new self( self::FORMAT, $site, $data['state'], $data['revision'], $data['reason'], null, $data['ends_at'], $data['paused_by'], $data['paused_at'], $data['changed_by'], $data['changed_at'], $data['last_action'] );
		} catch ( \Throwable ) {
			throw new \InvalidArgumentException( 'Emergency pause state is unavailable.' );
		}
	}

	/** The earlier control's view (absent, format 1 or format 2) as a pause record. */
	public static function from_control_state( EmergencyControlState $state ): self {
		if ( ! $state->initialized ) {
			return self::absent( $state->site_id );
		}
		if ( self::is_current_format( $state->original_bytes() ) ) {
			$record = self::from_json( $state->site_id, $state->original_bytes() );

			// The state read a passed end time as open; describe the same open state.
			return $record->paused() && $state->enabled() ? $record->auto_resume( (int) $record->ends_at ) : $record;
		}
		if ( $state->enabled() ) {
			return new self( 1, $state->site_id, self::STATE_OPEN, $state->revision, '', $state->reason_code, null, null, null, $state->actor_user_id, $state->changed_at_epoch, 'resume' );
		}

		return new self( 1, $state->site_id, self::STATE_PAUSED, $state->revision, '', $state->reason_code, null, $state->actor_user_id, $state->changed_at_epoch, $state->actor_user_id, $state->changed_at_epoch, 'pause' );
	}

	public function paused(): bool {
		return self::STATE_PAUSED === $this->state;
	}

	public function initialized(): bool {
		return 0 !== $this->format;
	}

	/** A pause whose end time has passed is open again, whether or not that is recorded yet. */
	public function expired( int $now ): bool {
		return $this->paused() && null !== $this->ends_at && $now >= $this->ends_at;
	}

	/** The reason code the earlier control's readers expect for this state. */
	public function control_reason_code(): string {
		if ( 1 === $this->format && null !== $this->legacy_reason_code ) {
			return $this->legacy_reason_code;
		}

		return $this->paused() ? 'operator_pause' : 'resume_verified';
	}

	public function pause( int $actor, int $at, string $reason, ?int $ends_at ): self {
		if ( $this->paused() ) {
			throw new EmergencyPauseRefusal( 'already_paused' );
		}
		self::assert_terms( $at, $reason, $ends_at );

		return new self( self::FORMAT, $this->site_id, self::STATE_PAUSED, $this->next_revision(), $reason, null, $ends_at, $actor, $at, $actor, $this->monotonic( $at ), 'pause' );
	}

	/** Change the reason or end time of a pause; null when nothing would change. */
	public function update( int $actor, int $at, string $reason, ?int $ends_at ): ?self {
		if ( ! $this->paused() ) {
			throw new EmergencyPauseRefusal( 'not_paused' );
		}
		self::assert_terms( $at, $reason, $ends_at );
		if ( self::FORMAT === $this->format && $reason === $this->reason && $ends_at === $this->ends_at ) {
			return null;
		}

		return new self( self::FORMAT, $this->site_id, self::STATE_PAUSED, $this->next_revision(), $reason, null, $ends_at, $this->paused_by, $this->paused_at, $actor, $this->monotonic( $at ), 'update' );
	}

	public function resume( int $actor, int $at ): self {
		if ( ! $this->paused() ) {
			throw new EmergencyPauseRefusal( 'not_paused' );
		}

		return new self( self::FORMAT, $this->site_id, self::STATE_OPEN, $this->next_revision(), '', null, null, null, null, $actor, $this->monotonic( $at ), 'resume' );
	}

	/** The end time passed: checkout opens again, recorded with no human actor. */
	public function auto_resume( int $at ): self {
		if ( ! $this->expired( $at ) ) {
			throw new EmergencyPauseRefusal( 'not_expired' );
		}

		return new self( self::FORMAT, $this->site_id, self::STATE_OPEN, $this->next_revision(), '', null, null, null, null, null, $this->monotonic( $at ), 'auto_resume' );
	}

	/** @throws EmergencyPauseInvalidInput when the state would not fit the option's 2 KiB limit. */
	public function to_json(): string {
		if ( self::FORMAT !== $this->format ) {
			throw new \LogicException( 'Only the current pause format is written.' );
		}
		try {
			$json = OperationJson::encode(
				(object) [
					'format_version' => self::FORMAT,
					'site_id'        => $this->site_id,
					'state'          => $this->state,
					'revision'       => $this->revision,
					'reason'         => $this->reason,
					'ends_at'        => $this->ends_at,
					'paused_by'      => $this->paused_by,
					'paused_at'      => $this->paused_at,
					'changed_by'     => $this->changed_by,
					'changed_at'     => $this->changed_at,
					'last_action'    => $this->last_action,
				]
			);
		} catch ( \Throwable ) {
			throw new EmergencyPauseInvalidInput( 'state_too_large' );
		}
		if ( strlen( $json ) > EmergencyControlState::MAX_BYTES ) {
			throw new EmergencyPauseInvalidInput( 'state_too_large' );
		}

		return $json;
	}

	/**
	 * Staff-only audit facts: no customer, cart, supplier or cost data.
	 *
	 * @return array<string, int|string|null>
	 */
	public function audit_facts(): array {
		return [
			'format_version'     => $this->format,
			'state'              => $this->state,
			'revision'           => $this->revision,
			'reason'             => $this->reason,
			'legacy_reason_code' => $this->legacy_reason_code,
			'ends_at'            => $this->ends_at,
			'paused_by'          => $this->paused_by,
			'paused_at'          => $this->paused_at,
			'changed_by'         => $this->changed_by,
			'changed_at'         => $this->changed_at,
		];
	}

	private function next_revision(): int {
		if ( $this->revision >= PHP_INT_MAX ) {
			throw new EmergencyPauseRefusal( 'revision_exhausted' );
		}

		return $this->revision + 1;
	}

	/** A change is never recorded as earlier than the state it replaces. */
	private function monotonic( int $at ): int {
		return max( $at, $this->changed_at ?? 0 );
	}

	private static function assert_terms( int $at, string $reason, ?int $ends_at ): void {
		if ( $at < 1 || ! EmergencyPauseReason::is_storable( $reason ) ) {
			throw new EmergencyPauseInvalidInput( 'reason_required' );
		}
		if ( null !== $ends_at && $ends_at <= $at ) {
			throw new EmergencyPauseInvalidInput( 'end_time_past' );
		}
	}

	private static function positive( ?int $value ): bool {
		return null !== $value && $value >= 1;
	}

	private function consistent(): bool {
		if ( $this->site_id < 1 || $this->revision < 1 || ! in_array( $this->format, [ 0, 1, self::FORMAT ], true )
			|| ! in_array( $this->state, [ self::STATE_OPEN, self::STATE_PAUSED ], true ) ) {
			return false;
		}
		if ( 0 === $this->format ) {
			return self::STATE_OPEN === $this->state && 1 === $this->revision && '' === $this->reason && null === $this->legacy_reason_code
				&& null === $this->ends_at && null === $this->paused_by && null === $this->paused_at && null === $this->changed_by
				&& null === $this->changed_at && null === $this->last_action;
		}
		if ( $this->revision < 2 || ! self::positive( $this->changed_at ) || ! in_array( $this->last_action, self::ACTIONS, true ) ) {
			return false;
		}
		if ( 1 === $this->format ) {
			$codes = $this->paused() ? self::LEGACY_PAUSE_REASONS : [ 'resume_verified' ];
			if ( '' !== $this->reason || null !== $this->ends_at || ! in_array( $this->legacy_reason_code, $codes, true ) || ! self::positive( $this->changed_by ) ) {
				return false;
			}
		} elseif ( null !== $this->legacy_reason_code ) {
			return false;
		}
		if ( $this->paused() ) {
			return in_array( $this->last_action, [ 'pause', 'update' ], true ) && self::positive( $this->paused_by ) && self::positive( $this->paused_at )
				&& self::positive( $this->changed_by ) && ( null === $this->ends_at || $this->ends_at >= 1 )
				&& ( 1 === $this->format || EmergencyPauseReason::is_storable( $this->reason ) );
		}
		if ( '' !== $this->reason || null !== $this->ends_at || null !== $this->paused_by || null !== $this->paused_at
			|| ! in_array( $this->last_action, [ 'resume', 'auto_resume' ], true ) ) {
			return false;
		}

		return 'auto_resume' === $this->last_action ? null === $this->changed_by : self::positive( $this->changed_by );
	}
}
