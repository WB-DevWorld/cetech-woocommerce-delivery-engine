<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentConcurrentEditException;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

/**
 * Tracking updates by staff and authorised API clients. Does not change shipment status.
 */
final class ShipmentTrackingService {

	public const CARRIER_MAX        = 255;
	public const TRACKING_NUMBER_MAX = 191;
	public const PUBLIC_NOTE_MAX    = 5000;

	public function __construct(
		private readonly ShipmentRepositoryInterface $shipments
	) {
	}

	/**
	 * @param ShipmentTrackingInput|null $expected What the caller believes the carrier, number and URL are
	 *                                             now. A null field is not checked. The other fields never are.
	 */
	public function save( int $shipment_id, ShipmentTrackingInput $input, ?int $actor_user_id, ?ShipmentTrackingInput $expected = null ): ShipmentTrackingSaveResult {
		$current = $shipment_id > 0 ? $this->shipments->findById( $shipment_id ) : null;

		if ( ! $current instanceof Shipment ) {
			return ShipmentTrackingSaveResult::failure(
				__( 'That shipment could not be found.', 'cetech-woocommerce-delivery-engine' ),
				ShipmentTrackingSaveResult::NOT_FOUND
			);
		}

		try {
			// An omitted field keeps its stored value untouched, not a re-parsed copy of it.
			$carrier  = null === $input->carrier ? $current->tracking_carrier_display : $this->sanitize_short_text( $input->carrier, self::CARRIER_MAX );
			$number   = null === $input->tracking_number ? $current->tracking_number : $this->sanitize_tracking_number( $input->tracking_number );
			$url      = null === $input->tracking_url ? $current->tracking_url : TrackingUrl::normalize( $input->tracking_url );
			$dispatch = $this->dispatch_at( $current, $input->dispatch_date );
			$note     = null === $input->public_note ? $current->public_note : $this->sanitize_note( $input->public_note );
		} catch ( \InvalidArgumentException $exception ) {
			return ShipmentTrackingSaveResult::failure( $this->error_message( $exception->getMessage() ), ShipmentTrackingSaveResult::INVALID );
		}

		if ( $current->isPickup() && ( null !== $carrier || null !== $number || null !== $url || null !== $dispatch ) ) {
			return ShipmentTrackingSaveResult::failure(
				__( 'A store pickup has no carrier, tracking or dispatch date. Only the public note can be saved.', 'cetech-woocommerce-delivery-engine' ),
				ShipmentTrackingSaveResult::PICKUP
			);
		}

		$updated = $current->withTrackingDetails( $number, $url, $carrier, $dispatch, $note );

		if ( $this->same_tracking( $current, $updated ) ) {
			return ShipmentTrackingSaveResult::success(
				$current,
				__( 'No tracking changes were needed.', 'cetech-woocommerce-delivery-engine' ),
				true
			);
		}

		if ( null !== $expected && ! $this->matches( $current, $expected ) ) {
			return $this->conflict();
		}

		try {
			// COR-032: only the tracking columns move, together with their events, guarded by the loaded values.
			$saved = $this->shipments->updateFieldsWithEvent(
				$current->id,
				[
					'tracking_number'          => $updated->tracking_number,
					'tracking_url'             => $updated->tracking_url,
					'tracking_carrier_display' => $updated->tracking_carrier_display,
					'dispatch_at'              => $updated->dispatch_at,
					'public_note'              => $updated->public_note,
				],
				[
					'tracking_number'          => $this->nullable( $current->tracking_number ),
					'tracking_url'             => $this->nullable( $current->tracking_url ),
					'tracking_carrier_display' => $this->nullable( $current->tracking_carrier_display ),
					'dispatch_at'              => $this->nullable( $current->dispatch_at ),
					'public_note'              => $this->nullable( $current->public_note ),
				],
				...$this->history_events( $current, $updated, $actor_user_id )
			);
		} catch ( ShipmentConcurrentEditException ) {
			return $this->conflict();
		}

		return ShipmentTrackingSaveResult::success(
			$saved,
			__( 'Shipment tracking was saved.', 'cetech-woocommerce-delivery-engine' )
		);
	}

	/** The staff form sends the shown date back with every save. An unchanged date keeps its stored time of day. */
	private function dispatch_at( Shipment $current, ?string $staff_date ): ?string {
		if ( null === $staff_date || ( '' !== trim( $staff_date ) && trim( $staff_date ) === ShipmentDispatchDate::to_staff_date( $current->dispatch_at ) ) ) {
			return $current->dispatch_at;
		}

		return ShipmentDispatchDate::from_staff_date( $staff_date );
	}

	private function conflict(): ShipmentTrackingSaveResult {
		return ShipmentTrackingSaveResult::failure(
			__( 'This shipment changed while you were editing it. Reload the page and try again.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentTrackingSaveResult::CONFLICT
		);
	}

	/** Compared with what readers are shown: a stored URL that is not safe to show counts as none. */
	private function matches( Shipment $current, ShipmentTrackingInput $expected ): bool {
		$url = TrackingUrl::is_safe_http_url( $current->tracking_url ) ? TrackingUrl::normalize( (string) $current->tracking_url ) : null;

		foreach ( [
			[ $expected->carrier, $current->tracking_carrier_display ],
			[ $expected->tracking_number, $current->tracking_number ],
			[ $expected->tracking_url, $url ],
		] as [ $believed, $stored ] ) {
			if ( null !== $believed && $this->nullable( $believed ) !== $this->nullable( $stored ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @return list<ShipmentEvent>
	 */
	private function history_events( Shipment $before, Shipment $after, ?int $actor_user_id ): array {
		$events           = [];
		$tracking_changed = ! $this->same_identity( $before, $after ) || $this->nullable( $before->dispatch_at ) !== $this->nullable( $after->dispatch_at );
		$note_changed     = $this->nullable( $before->public_note ) !== $this->nullable( $after->public_note );

		if ( $tracking_changed ) {
			$had = $before->hasPublicTracking() || '' !== (string) $this->nullable( $before->dispatch_at );
			$has = $after->hasPublicTracking() || '' !== (string) $this->nullable( $after->dispatch_at );
			$type = ( ! $had && $has ) ? ShipmentEventType::TrackingAdded : ShipmentEventType::TrackingUpdated;

			$events[] = ShipmentEvent::create(
				$before->id,
				$type,
				ShipmentEventSource::Staff,
				null,
				null,
				$this->tracking_event_note( $type, $had, $has ),
				null,
				$actor_user_id
			);
		}

		if ( $note_changed ) {
			$events[] = ShipmentEvent::create(
				$before->id,
				ShipmentEventType::NoteAdded,
				ShipmentEventSource::Staff,
				null,
				null,
				__( 'Public shipment note updated.', 'cetech-woocommerce-delivery-engine' ),
				null,
				$actor_user_id
			);
		}

		return $events;
	}

	private function tracking_event_note( ShipmentEventType $type, bool $had, bool $has ): string {
		if ( ShipmentEventType::TrackingAdded === $type ) {
			return __( 'Tracking added.', 'cetech-woocommerce-delivery-engine' );
		}

		if ( $had && ! $has ) {
			return __( 'Tracking details were cleared.', 'cetech-woocommerce-delivery-engine' );
		}

		return __( 'Tracking updated.', 'cetech-woocommerce-delivery-engine' );
	}

	private function same_tracking( Shipment $left, Shipment $right ): bool {
		return $this->same_identity( $left, $right )
			&& $this->nullable( $left->dispatch_at ) === $this->nullable( $right->dispatch_at )
			&& $this->nullable( $left->public_note ) === $this->nullable( $right->public_note );
	}

	private function same_identity( Shipment $left, Shipment $right ): bool {
		return $this->nullable( $left->tracking_number ) === $this->nullable( $right->tracking_number )
			&& $this->nullable( $left->tracking_url ) === $this->nullable( $right->tracking_url )
			&& $this->nullable( $left->tracking_carrier_display ) === $this->nullable( $right->tracking_carrier_display );
	}

	private function sanitize_short_text( string $raw, int $max ): ?string {
		$value = $this->sanitize_text( $raw );

		if ( null === $value ) {
			return null;
		}

		if ( strlen( $value ) > $max ) {
			throw new \InvalidArgumentException( 'field_too_long' );
		}

		return $value;
	}

	private function sanitize_tracking_number( string $raw ): ?string {
		$value = $this->sanitize_text( $raw );

		if ( null === $value ) {
			return null;
		}

		if ( strlen( $value ) > self::TRACKING_NUMBER_MAX ) {
			throw new \InvalidArgumentException( 'tracking_number_too_long' );
		}

		return $value;
	}

	private function sanitize_note( string $raw ): ?string {
		$value = function_exists( 'sanitize_textarea_field' )
			? sanitize_textarea_field( $raw )
			: trim( strip_tags( $raw ) );

		if ( '' === $value ) {
			return null;
		}

		if ( strlen( $value ) > self::PUBLIC_NOTE_MAX ) {
			throw new \InvalidArgumentException( 'public_note_too_long' );
		}

		return $value;
	}

	private function sanitize_text( string $raw ): ?string {
		$value = function_exists( 'sanitize_text_field' )
			? sanitize_text_field( $raw )
			: trim( strip_tags( $raw ) );

		return '' === $value ? null : $value;
	}

	private function nullable( ?string $value ): ?string {
		$value = trim( (string) $value );

		return '' === $value ? null : $value;
	}

	private function error_message( string $code ): string {
		return match ( $code ) {
			'tracking_url_unsafe' => __( 'The tracking URL is not allowed. Use a web address that starts with http or https.', 'cetech-woocommerce-delivery-engine' ),
			'tracking_url_invalid', 'tracking_url_too_long' => __( 'Enter a valid tracking web address, or leave the tracking URL blank.', 'cetech-woocommerce-delivery-engine' ),
			'dispatch_date_invalid' => __( 'Enter a valid dispatch date, or leave the dispatch date blank.', 'cetech-woocommerce-delivery-engine' ),
			'tracking_number_too_long' => __( 'The tracking number is too long.', 'cetech-woocommerce-delivery-engine' ),
			'public_note_too_long' => __( 'The public shipment note is too long.', 'cetech-woocommerce-delivery-engine' ),
			default => __( 'Those tracking details could not be saved. Please check the form and try again.', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
