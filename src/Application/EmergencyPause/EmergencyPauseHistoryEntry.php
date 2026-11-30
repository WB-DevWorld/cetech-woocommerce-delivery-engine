<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\EmergencyPause;

use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;

/** One audit row of the pause, read back defensively for display. */
final readonly class EmergencyPauseHistoryEntry {

	private function __construct(
		public string $action,
		public ?int $actor_user_id,
		public int $site_id,
		public int $at,
		public string $state_before,
		public string $state_after,
		public int $revision_after,
		public string $reason,
		public ?string $legacy_reason_code,
		public ?int $ends_at
	) {}

	/** @param array<string, mixed> $row An audit log row (values may be JSON strings or arrays). */
	public static function from_row( array $row ): ?self {
		$action = (string) ( $row['action'] ?? '' );
		if ( ! str_starts_with( $action, EmergencyPauseAuditTrail::ACTION_PREFIX ) || EmergencyPauseAuditTrail::ENTITY_TYPE !== ( $row['entity_type'] ?? null ) ) {
			return null;
		}
		$action = substr( $action, strlen( EmergencyPauseAuditTrail::ACTION_PREFIX ) );
		$before = self::decode( $row['previous_value'] ?? null );
		$after  = self::decode( $row['new_value'] ?? null );
		if ( ! in_array( $action, EmergencyPauseRecord::ACTIONS, true ) || null === $before || null === $after ) {
			return null;
		}
		$states = [ EmergencyPauseRecord::STATE_OPEN, EmergencyPauseRecord::STATE_PAUSED ];
		if ( ! in_array( $before['state'] ?? null, $states, true ) || ! in_array( $after['state'] ?? null, $states, true ) ) {
			return null;
		}
		$at = self::int_or_null( $after['at'] ?? null ) ?? self::created_at( $row['created_at'] ?? null );
		if ( null === $at ) {
			return null;
		}
		// The reason of a resume is the reason of the pause it ended.
		$source = EmergencyPauseRecord::STATE_PAUSED === $after['state'] ? $after : $before;

		return new self(
			$action,
			self::int_or_null( $row['actor_user_id'] ?? null ),
			(int) ( $row['entity_id'] ?? 0 ),
			$at,
			(string) $before['state'],
			(string) $after['state'],
			self::int_or_null( $after['revision'] ?? null ) ?? 0,
			is_string( $source['reason'] ?? null ) ? $source['reason'] : '',
			is_string( $source['legacy_reason_code'] ?? null ) ? $source['legacy_reason_code'] : null,
			self::int_or_null( $source['ends_at'] ?? null )
		);
	}

	/** @return array<string, mixed>|null */
	private static function decode( mixed $value ): ?array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 65536 ) {
			return null;
		}
		$decoded = json_decode( $value, true, 4 );

		return is_array( $decoded ) ? $decoded : null;
	}

	private static function int_or_null( mixed $value ): ?int {
		if ( is_int( $value ) && $value > 0 ) {
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]{0,17}\z/D', $value ) ) {
			return (int) $value;
		}

		return null;
	}

	private static function created_at( mixed $value ): ?int {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );

		return $time instanceof \DateTimeImmutable ? $time->getTimestamp() : null;
	}
}
