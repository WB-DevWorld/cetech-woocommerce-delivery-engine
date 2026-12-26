<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentConcurrentEditException;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Support\Logger;

/**
 * Authoritative shipment status mutations. Presentation and WooCommerce hooks
 * must not apply status changes themselves.
 *
 * COR-032: the status column and its StatusChanged event are written in one guarded
 * transaction; an automatic retry that finds the row already at the target status but
 * without its event repairs the missing event instead of skipping.
 */
final class ShipmentStatusService {

	public const REASON_MAX = 1000;

	public const REASON_ORDER_CANCELLED            = 'order_cancelled';
	public const REASON_SHIPMENT_QUANTITIES_REFUNDED = 'shipment_quantities_refunded';

	public const CORRECTION_MARKER = 'correction';

	/**
	 * Fires after an ordinary status change is saved: ( int $shipment_id, string $status_code ).
	 * Corrections and automatic cancellations do not fire it, because customer emails hang on it.
	 */
	public const STATUS_RECORDED_ACTION = 'cetech_de_shipment_status_recorded';

	public function __construct(
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentOperationsIssueStore $issues
	) {
	}

	public function change( int $shipment_id, ShipmentStatus $target, ShipmentStatusChangeRequest $request ): ShipmentStatusChangeResult {
		if ( $shipment_id <= 0 ) {
			return ShipmentStatusChangeResult::failure(
				__( 'That shipment could not be found.', 'cetech-woocommerce-delivery-engine' ),
				'shipment_not_found'
			);
		}

		$current = $this->shipments->findById( $shipment_id );

		if ( ! $current instanceof Shipment ) {
			return ShipmentStatusChangeResult::failure(
				__( 'That shipment could not be found.', 'cetech-woocommerce-delivery-engine' ),
				'shipment_not_found'
			);
		}

		if ( $current->status === $target ) {
			if ( ShipmentStatusChangeMode::Automatic === $request->mode && ! $this->has_status_event_to( $shipment_id, $target ) ) {
				// A partial earlier write left the row terminal without its attributable event: repair it.
				$reason = $this->sanitize_reason( $request->reason );
				$this->shipments->appendEvent(
					ShipmentEvent::create(
						$current->id,
						ShipmentEventType::StatusChanged,
						$request->source,
						null,
						$target,
						null,
						$reason,
						$request->actor_user_id
					)
				);

				return ShipmentStatusChangeResult::success(
					$current,
					__( 'Shipment status was updated.', 'cetech-woocommerce-delivery-engine' )
				);
			}

			return ShipmentStatusChangeResult::success(
				$current,
				__( 'The shipment already has that status.', 'cetech-woocommerce-delivery-engine' ),
				true
			);
		}

		$correction = ShipmentStatusChangeMode::Correction === $request->mode;

		// Not even a correction may give a pickup a delivery status, or the other way round.
		if ( ! $target->applies_to( $current->fulfilment_choice ) ) {
			return ShipmentStatusChangeResult::failure(
				__( 'That status does not fit this record. Pickups are collected, deliveries are delivered.', 'cetech-woocommerce-delivery-engine' ),
				'transition_not_allowed'
			);
		}

		if ( ShipmentStatusChangeMode::Automatic === $request->mode ) {
			if ( ShipmentStatus::Cancelled !== $target || ! ShipmentStatusTransitionPolicy::allows_automatic_cancel( $current->status ) ) {
				return ShipmentStatusChangeResult::failure(
					__( 'That shipment status cannot be changed automatically.', 'cetech-woocommerce-delivery-engine' ),
					'transition_not_allowed'
				);
			}
		} elseif ( ! $correction && ! ShipmentStatusTransitionPolicy::allows_normal( $current->status, $target, $current->fulfilment_choice ) ) {
			return ShipmentStatusChangeResult::failure(
				__( 'That shipment status change is not allowed.', 'cetech-woocommerce-delivery-engine' ),
				'transition_not_allowed'
			);
		}

		$reason = $this->sanitize_reason( $request->reason );
		$needs_reason = ShipmentStatusTransitionPolicy::requires_reason( $current->status, $target, $correction )
			|| ShipmentStatusChangeMode::Automatic === $request->mode;

		if ( $needs_reason && null === $reason ) {
			return ShipmentStatusChangeResult::failure(
				__( 'Enter a reason for this shipment status change.', 'cetech-woocommerce-delivery-engine' ),
				'reason_required'
			);
		}

		$fields = [ 'status' => $target->value ];
		if ( ShipmentStatus::Delivered === $target ) {
			$fields['delivered_at'] = $request->occurred_at ?? gmdate( 'Y-m-d H:i:s' );
		} elseif ( ShipmentStatus::Delivered === $current->status ) {
			// A correction: it was not delivered after all.
			$fields['delivered_at'] = null;
		}
		if ( ShipmentStatus::Dispatched === $target ) {
			// A date staff typed before stays, unless the caller reports the real time.
			$fields['dispatch_at'] = $request->occurred_at ?? $current->dispatch_at ?? gmdate( 'Y-m-d H:i:s' );
		} elseif ( $this->is_back_in_store( $current->status, $target ) ) {
			// The goods are prepared again, so the next dispatch gets a date of its own.
			$fields['dispatch_at'] = null;
		}

		try {
			$saved = $this->shipments->updateFieldsWithEvent(
				$current->id,
				$fields,
				[ 'status' => $current->status->value ],
				ShipmentEvent::create(
					$current->id,
					ShipmentEventType::StatusChanged,
					$request->source,
					$current->status,
					$target,
					$correction ? self::CORRECTION_MARKER : null,
					$reason,
					$request->actor_user_id
				)
			);
		} catch ( ShipmentConcurrentEditException ) {
			return ShipmentStatusChangeResult::failure(
				__( 'This shipment changed while you were editing it. Reload the page and try again.', 'cetech-woocommerce-delivery-engine' ),
				'concurrent_edit'
			);
		}

		if ( $this->clears_operational_issues( $saved->status ) ) {
			$this->issues->clear_shipment( $saved->id );
		}

		if ( ShipmentStatusChangeMode::Normal === $request->mode ) {
			$this->announce( $saved );
		}

		return ShipmentStatusChangeResult::success(
			$saved,
			__( 'Shipment status was updated.', 'cetech-woocommerce-delivery-engine' )
		);
	}

	/**
	 * Starts the days of CollectionHold again from today for a pickup that waits for its customer.
	 * Written as a history note, so no email, webhook or status change goes out.
	 */
	public function keep_for_collection( int $shipment_id, string $reason, ?int $actor_user_id ): ShipmentStatusChangeResult {
		$current = $shipment_id > 0 ? $this->shipments->findById( $shipment_id ) : null;

		if ( ! $current instanceof Shipment ) {
			return ShipmentStatusChangeResult::failure(
				__( 'That shipment could not be found.', 'cetech-woocommerce-delivery-engine' ),
				'shipment_not_found'
			);
		}

		if ( ShipmentStatus::ReadyForCollection !== $current->status ) {
			return ShipmentStatusChangeResult::failure(
				__( 'Only a pickup that is ready for collection can be kept longer.', 'cetech-woocommerce-delivery-engine' ),
				'transition_not_allowed'
			);
		}

		$ready = [ 'status' => ShipmentStatus::ReadyForCollection->value ];

		try {
			$saved = $this->shipments->updateFieldsWithEvent(
				$current->id,
				$ready,
				$ready,
				ShipmentEvent::create(
					$current->id,
					ShipmentEventType::NoteAdded,
					ShipmentEventSource::Staff,
					null,
					ShipmentStatus::ReadyForCollection,
					null,
					$this->sanitize_reason( $reason ),
					$actor_user_id
				)
			);
		} catch ( ShipmentConcurrentEditException ) {
			return ShipmentStatusChangeResult::failure(
				__( 'This shipment changed while you were editing it. Reload the page and try again.', 'cetech-woocommerce-delivery-engine' ),
				'concurrent_edit'
			);
		}

		return ShipmentStatusChangeResult::success(
			$saved,
			/* translators: %d: number of days */
			sprintf( __( 'This pickup is now kept for %d days from today.', 'cetech-woocommerce-delivery-engine' ), CollectionHold::DAYS )
		);
	}

	/**
	 * Records that the goods of a delivery are packed, or that they are not packed after all. Written as
	 * a history note, so no email, webhook or status change goes out.
	 */
	public function record_packed( int $shipment_id, bool $packed, ?int $actor_user_id ): ShipmentStatusChangeResult {
		$current = $shipment_id > 0 ? $this->shipments->findById( $shipment_id ) : null;

		if ( ! $current instanceof Shipment ) {
			return ShipmentStatusChangeResult::failure(
				__( 'That shipment could not be found.', 'cetech-woocommerce-delivery-engine' ),
				'shipment_not_found'
			);
		}

		if ( ShipmentStatus::Processing !== $current->status || $current->isPickup() ) {
			return ShipmentStatusChangeResult::failure(
				__( 'Packing can only be recorded while a delivery is being packed.', 'cetech-woocommerce-delivery-engine' ),
				'transition_not_allowed'
			);
		}

		$message = $packed
			? __( 'The goods are recorded as packed.', 'cetech-woocommerce-delivery-engine' )
			: __( 'The goods are recorded as not packed.', 'cetech-woocommerce-delivery-engine' );

		if ( $packed === DeliveryJourney::is_packed( $current, $this->shipments->findEvents( $current->id ) ) ) {
			return ShipmentStatusChangeResult::success( $current, $message, true );
		}

		$processing = [ 'status' => ShipmentStatus::Processing->value ];

		try {
			$saved = $this->shipments->updateFieldsWithEvent(
				$current->id,
				$processing,
				$processing,
				ShipmentEvent::create(
					$current->id,
					ShipmentEventType::NoteAdded,
					ShipmentEventSource::Staff,
					null,
					null,
					null,
					$packed ? DeliveryJourney::NOTE_PACKED : DeliveryJourney::NOTE_NOT_PACKED,
					$actor_user_id
				)
			);
		} catch ( ShipmentConcurrentEditException ) {
			return ShipmentStatusChangeResult::failure(
				__( 'This shipment changed while you were editing it. Reload the page and try again.', 'cetech-woocommerce-delivery-engine' ),
				'concurrent_edit'
			);
		}

		return ShipmentStatusChangeResult::success( $saved, $message );
	}

	/** The status is already saved, so a failing listener must not report the change as failed. */
	private function announce( Shipment $shipment ): void {
		try {
			do_action( self::STATUS_RECORDED_ACTION, $shipment->id, $shipment->status->value );
		} catch ( \Throwable ) {
			( new Logger() )->error(
				'A listener failed after a shipment status change.',
				[
					'shipment_id' => $shipment->id,
					'status'      => $shipment->status->value,
				]
			);
		}
	}

	private function is_back_in_store( ShipmentStatus $from, ShipmentStatus $to ): bool {
		return in_array( $to, [ ShipmentStatus::AwaitingFulfilment, ShipmentStatus::Processing ], true )
			&& in_array( $from, [ ShipmentStatus::Dispatched, ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery, ShipmentStatus::FailedAttempt, ShipmentStatus::ReturnedToStore, ShipmentStatus::Delivered ], true );
	}

	public function target_from_request( string $raw ): ?ShipmentStatus {
		return ShipmentStatus::tryFromMachineCode( sanitize_key( $raw ) );
	}

	private function has_status_event_to( int $shipment_id, ShipmentStatus $target ): bool {
		foreach ( $this->shipments->findEvents( $shipment_id ) as $event ) {
			if ( $event->event_type->is( ShipmentEventType::StatusChanged ) && $event->to_status === $target ) {
				return true;
			}
		}

		return false;
	}

	private function clears_operational_issues( ShipmentStatus $status ): bool {
		return ShipmentStatusTransitionPolicy::is_terminal( $status );
	}

	private function sanitize_reason( string $raw ): ?string {
		$value = function_exists( 'sanitize_textarea_field' )
			? sanitize_textarea_field( $raw )
			: trim( strip_tags( $raw ) );

		if ( '' === $value ) {
			return null;
		}

		if ( strlen( $value ) > self::REASON_MAX ) {
			return substr( $value, 0, self::REASON_MAX );
		}

		return $value;
	}
}
