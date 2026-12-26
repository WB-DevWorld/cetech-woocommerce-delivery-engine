<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;

/**
 * Where one shipment is on its way from order to customer, for staff.
 *
 * The one place that turns recorded facts into a step, a list and a next action. The list of work,
 * the shipment's own page, Today's Deliveries and the order all read it, so they always agree.
 * It decides nothing that ShipmentStatusTransitionPolicy does not allow.
 */
final class DeliveryJourney {

	public const CHECK   = 'check';
	public const PACK    = 'pack';
	public const SEND    = 'send';
	public const DELIVER = 'deliver';
	public const PREPARE = 'prepare';
	public const COLLECT = 'collect';

	public const STAGE_NEW      = 'new';
	public const STAGE_PACK     = 'pack';
	public const STAGE_SEND     = 'send';
	public const STAGE_ROAD     = 'road';
	public const STAGE_COLLECT  = 'collect';
	public const STAGE_PROBLEM  = 'problem';
	public const STAGE_FINISHED = 'finished';

	/** Lists of open work, in the order the work happens. */
	public const OPEN_STAGES = [ self::STAGE_NEW, self::STAGE_PACK, self::STAGE_SEND, self::STAGE_ROAD, self::STAGE_COLLECT, self::STAGE_PROBLEM ];

	/** Lists whose next action is always the shop's own. The others may wait for a rider or a customer. */
	public const SHOP_STAGES = [ self::STAGE_PROBLEM, self::STAGE_NEW, self::STAGE_PACK, self::STAGE_SEND ];

	/** Notes in the history that say whether the goods are packed. Older versions show them as a plain note. */
	public const NOTE_PACKED     = 'goods_packed';
	public const NOTE_NOT_PACKED = 'goods_not_packed';

	private function __construct(
		public readonly ShipmentStatus $status,
		public readonly bool $pickup,
		public readonly string $step,
		public readonly string $stage,
		/** The delivery ends at a bus or parcel station, not at the customer's address. */
		public readonly bool $station = false
	) {
	}

	/**
	 * @param bool                $packed        Whether staff recorded that the goods are packed.
	 * @param ShipmentStatus|null $before_delay  What the shipment was before it became Delayed.
	 */
	public static function of( Shipment $shipment, bool $packed = false, ?ShipmentStatus $before_delay = null ): self {
		$pickup = $shipment->isPickup();
		$status = $shipment->status;

		return new self( $status, $pickup, self::step_for( ShipmentStatus::Delayed === $status ? ( $before_delay ?? ShipmentStatus::Processing ) : $status, $pickup, $packed ), self::stage_for( $status, $pickup, $packed ), StationDeliveryOptions::serves( $shipment ) );
	}

	/**
	 * @param list<ShipmentEvent> $events Oldest first.
	 */
	public static function from_history( Shipment $shipment, array $events ): self {
		return self::of( $shipment, self::is_packed( $shipment, $events ), self::before_delay( $shipment, $events ) );
	}

	/**
	 * The steps in the order they happen.
	 *
	 * @return list<string>
	 */
	public function steps(): array {
		return $this->pickup ? [ self::CHECK, self::PREPARE, self::COLLECT ] : [ self::CHECK, self::PACK, self::SEND, self::DELIVER ];
	}

	/** Counted from 1. */
	public function number( string $step = '' ): int {
		return 1 + (int) array_search( '' === $step ? $this->step : $step, $this->steps(), true );
	}

	public function is_finished(): bool {
		return self::STAGE_FINISHED === $this->stage;
	}

	public function is_cancelled(): bool {
		return ShipmentStatus::Cancelled === $this->status;
	}

	public function is_done( string $step ): bool {
		if ( $this->is_cancelled() ) {
			return false;
		}

		return in_array( $step, $this->steps(), true ) && ( $this->is_finished() || $this->number( $step ) < $this->number() );
	}

	/** Whether staff wait for somebody else now: a rider, a courier or the customer. */
	public function is_waiting(): bool {
		return in_array( $this->status, [ ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery, ShipmentStatus::ReadyForCollection ], true );
	}

	/**
	 * The ordinary next status, or null when there is none, when the next step is to record that the goods
	 * are packed, or when the status does not fit the way the customer gets the goods.
	 */
	public function next_status( ?ShipmentStatus $before_delay = null ): ?ShipmentStatus {
		$next = match ( $this->status ) {
			ShipmentStatus::AwaitingFulfilment, ShipmentStatus::ReturnedToStore => ShipmentStatus::Processing,
			ShipmentStatus::Processing => $this->pickup ? ShipmentStatus::ReadyForCollection : ( self::SEND === $this->step ? ShipmentStatus::Dispatched : null ),
			ShipmentStatus::Dispatched => $this->station ? ShipmentStatus::InTransit : ShipmentStatus::OutForDelivery,
			ShipmentStatus::FailedAttempt => ShipmentStatus::OutForDelivery,
			ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery => ShipmentStatus::Delivered,
			ShipmentStatus::ReadyForCollection => ShipmentStatus::Collected,
			ShipmentStatus::Delayed => null !== $before_delay && $this->allows( $before_delay ) ? $before_delay : ShipmentStatus::Processing,
			default => null,
		};

		return null !== $next && $this->allows( $next ) ? $next : null;
	}

	/**
	 * Whether staff are offered this status now. A parcel for a station goes from the shop to the station,
	 * and what the station does with it is not a rider's trip of ours. The status stays allowed elsewhere.
	 */
	public function offers( ShipmentStatus $target ): bool {
		return ! $this->station || ShipmentStatus::OutForDelivery !== $target || ! in_array( $this->status, [ ShipmentStatus::Dispatched, ShipmentStatus::InTransit ], true );
	}

	/**
	 * The status a shipment had while it was at this step. Used to go back when something was recorded by mistake.
	 */
	public static function status_at( string $step, bool $station = false ): ?ShipmentStatus {
		return match ( $step ) {
			self::CHECK => ShipmentStatus::AwaitingFulfilment,
			self::PACK, self::PREPARE, self::SEND => ShipmentStatus::Processing,
			self::DELIVER => $station ? ShipmentStatus::InTransit : ShipmentStatus::OutForDelivery,
			self::COLLECT => ShipmentStatus::ReadyForCollection,
			default => null,
		};
	}

	/**
	 * Packed counts only since the last change of status: goods that came back must be packed again.
	 *
	 * @param list<ShipmentEvent> $events Oldest first.
	 */
	public static function is_packed( Shipment $shipment, array $events ): bool {
		if ( $shipment->isPickup() || ShipmentStatus::Processing !== $shipment->status ) {
			return false;
		}

		foreach ( array_reverse( $events ) as $event ) {
			if ( $event->event_type->is( ShipmentEventType::StatusChanged ) ) {
				return false;
			}

			if ( self::is_packing_note( $event ) ) {
				return self::NOTE_PACKED === $event->internal_note;
			}
		}

		return false;
	}

	public static function is_packing_note( ShipmentEvent $event ): bool {
		return $event->event_type->is( ShipmentEventType::NoteAdded ) && in_array( $event->internal_note, [ self::NOTE_PACKED, self::NOTE_NOT_PACKED ], true );
	}

	/**
	 * @param list<ShipmentEvent> $events Oldest first.
	 */
	public static function before_delay( Shipment $shipment, array $events ): ?ShipmentStatus {
		if ( ShipmentStatus::Delayed !== $shipment->status ) {
			return null;
		}

		foreach ( array_reverse( $events ) as $event ) {
			if ( $event->event_type->is( ShipmentEventType::StatusChanged ) && ShipmentStatus::Delayed === $event->to_status ) {
				return $event->from_status;
			}
		}

		return null;
	}

	/**
	 * Statuses whose shipments can be in a list.
	 *
	 * @return list<ShipmentStatus>
	 */
	public static function statuses_in( string $stage ): array {
		return match ( $stage ) {
			self::STAGE_NEW => [ ShipmentStatus::AwaitingFulfilment ],
			self::STAGE_PACK, self::STAGE_SEND => [ ShipmentStatus::Processing ],
			self::STAGE_ROAD => [ ShipmentStatus::Dispatched, ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery ],
			self::STAGE_COLLECT => [ ShipmentStatus::ReadyForCollection ],
			self::STAGE_PROBLEM => ShipmentStatusTransitionPolicy::attention_statuses(),
			default => [ ShipmentStatus::Delivered, ShipmentStatus::Collected, ShipmentStatus::Cancelled ],
		};
	}

	private function allows( ShipmentStatus $target ): bool {
		return ShipmentStatusTransitionPolicy::allows_normal( $this->status, $target, $this->pickup ? FulfilmentChoice::StorePickup->value : '' );
	}

	private static function step_for( ShipmentStatus $status, bool $pickup, bool $packed ): string {
		return match ( $status ) {
			ShipmentStatus::AwaitingFulfilment => self::CHECK,
			ShipmentStatus::Processing => $pickup ? self::PREPARE : ( $packed ? self::SEND : self::PACK ),
			ShipmentStatus::Cancelled => self::CHECK,
			default => $pickup ? self::COLLECT : self::DELIVER,
		};
	}

	private static function stage_for( ShipmentStatus $status, bool $pickup, bool $packed ): string {
		foreach ( self::OPEN_STAGES as $stage ) {
			if ( in_array( $status, self::statuses_in( $stage ), true ) ) {
				return ShipmentStatus::Processing === $status && ! $pickup && $packed ? self::STAGE_SEND : $stage;
			}
		}

		return self::STAGE_FINISHED;
	}
}
