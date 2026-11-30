<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseHistoryEntry;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;

/**
 * Staff wording shared by the banner and the control screen. The state is always written out
 * in words; colour is only a second signal. Output is plain text: callers escape it.
 */
final class EmergencyPauseStaffView {

	/** @var \Closure(): \DateTimeZone */
	private \Closure $timezone;

	/** @var \Closure(int): ?string */
	private \Closure $user_name;

	/**
	 * @param callable(): \DateTimeZone|null $timezone
	 * @param callable(int): ?string|null    $user_name
	 */
	public function __construct( ?callable $timezone = null, ?callable $user_name = null ) {
		$this->timezone  = null === $timezone
			? static fn (): \DateTimeZone => function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' )
			: \Closure::fromCallable( $timezone );
		$this->user_name = null === $user_name
			? static function ( int $id ): ?string {
				$user = function_exists( 'get_userdata' ) ? get_userdata( $id ) : false;
				$name = is_object( $user ) && isset( $user->display_name ) ? trim( (string) $user->display_name ) : '';

				return '' === $name ? null : $name;
			}
			: \Closure::fromCallable( $user_name );
	}

	public function timezone(): \DateTimeZone {
		return ( $this->timezone )();
	}

	public function state_sentence( EmergencyPauseRecord $record ): string {
		return $record->paused()
			? __( 'Delivery checkout is paused.', 'cetech-woocommerce-delivery-engine' )
			: __( 'Delivery checkout is open.', 'cetech-woocommerce-delivery-engine' );
	}

	public function state_label( string $state ): string {
		return EmergencyPauseRecord::STATE_PAUSED === $state
			? __( 'Paused', 'cetech-woocommerce-delivery-engine' )
			: __( 'Open', 'cetech-woocommerce-delivery-engine' );
	}

	public function reason( EmergencyPauseRecord $record ): string {
		return $this->reason_text( $record->reason, $record->legacy_reason_code );
	}

	public function reason_text( string $reason, ?string $legacy_reason_code ): string {
		if ( '' !== $reason ) {
			return $reason;
		}

		return match ( $legacy_reason_code ) {
			'operator_pause'    => __( 'Operator pause (recorded by the earlier checkout control)', 'cetech-woocommerce-delivery-engine' ),
			'incident_pause'    => __( 'Incident pause (recorded by the earlier checkout control)', 'cetech-woocommerce-delivery-engine' ),
			'maintenance_pause' => __( 'Maintenance pause (recorded by the earlier checkout control)', 'cetech-woocommerce-delivery-engine' ),
			default             => __( 'No reason recorded', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	public function person( ?int $user_id ): string {
		if ( null === $user_id || $user_id < 1 ) {
			return __( 'Automatic (end time reached)', 'cetech-woocommerce-delivery-engine' );
		}
		$name = null;
		try {
			$name = ( $this->user_name )( $user_id );
		} catch ( \Throwable ) {
			$name = null;
		}

		/* translators: %d: WordPress user ID. */
		return is_string( $name ) && '' !== $name ? $name : sprintf( __( 'User #%d', 'cetech-woocommerce-delivery-engine' ), $user_id );
	}

	/** A time in the site time zone, with the zone named so staff never guess. */
	public function time( int $timestamp ): string {
		$timezone = $this->timezone();
		$local    = function_exists( 'wp_date' )
			? (string) wp_date( 'j M Y, H:i', $timestamp, $timezone )
			: ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( 'j M Y, H:i' );

		return $local . ' (' . $this->zone_name( $timezone ) . ')';
	}

	public function end_time_sentence( EmergencyPauseRecord $record ): string {
		if ( null === $record->ends_at ) {
			return __( 'No end time. Checkout stays paused until an administrator resumes it.', 'cetech-woocommerce-delivery-engine' );
		}

		/* translators: %s: date and time in the site time zone. */
		return sprintf( __( 'Ends %s. Checkout opens again automatically then.', 'cetech-woocommerce-delivery-engine' ), $this->time( $record->ends_at ) );
	}

	public function paused_since_sentence( EmergencyPauseRecord $record ): string {
		$who = $this->person( $record->paused_by );
		if ( null === $record->paused_at ) {
			/* translators: %s: name of the person who paused checkout. */
			return sprintf( __( 'Paused by %s.', 'cetech-woocommerce-delivery-engine' ), $who );
		}

		/* translators: 1: name of the person who paused checkout, 2: date and time. */
		return sprintf( __( 'Paused by %1$s since %2$s.', 'cetech-woocommerce-delivery-engine' ), $who, $this->time( $record->paused_at ) );
	}

	public function action_label( string $action ): string {
		return match ( $action ) {
			'pause'       => __( 'Paused', 'cetech-woocommerce-delivery-engine' ),
			'update'      => __( 'Reason or end time changed', 'cetech-woocommerce-delivery-engine' ),
			'resume'      => __( 'Resumed', 'cetech-woocommerce-delivery-engine' ),
			'auto_resume' => __( 'Opened automatically at the end time', 'cetech-woocommerce-delivery-engine' ),
			default       => __( 'Changed', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	public function history_state( EmergencyPauseHistoryEntry $entry ): string {
		/* translators: 1: state before, 2: state after. */
		return sprintf( __( '%1$s to %2$s', 'cetech-woocommerce-delivery-engine' ), $this->state_label( $entry->state_before ), $this->state_label( $entry->state_after ) );
	}

	public function zone_name( \DateTimeZone $timezone ): string {
		$name = $timezone->getName();

		return in_array( $name, [ '+00:00', 'UTC', 'Z' ], true ) ? 'UTC' : $name;
	}
}
