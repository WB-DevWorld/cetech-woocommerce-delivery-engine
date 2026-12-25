<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

/**
 * One ordinary status change for several deliveries. Each goes through ShipmentStatusService, so the
 * allowed steps, the history and the customer emails are the same as on the shipment's own page.
 */
final class ShipmentBulkStatusService {

	/** Each change can send an email, and one request must finish them all. */
	public const LIMIT = 50;

	public function __construct(
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentStatusService $status
	) {
	}

	/**
	 * Steps staff may record for several deliveries at once. Cancelling stays on the shipment's own page.
	 *
	 * @return list<ShipmentStatus>
	 */
	public static function targets(): array {
		return [
			ShipmentStatus::Processing,
			ShipmentStatus::Dispatched,
			ShipmentStatus::InTransit,
			ShipmentStatus::OutForDelivery,
			ShipmentStatus::Delivered,
			ShipmentStatus::FailedAttempt,
			ShipmentStatus::ReturnedToStore,
			ShipmentStatus::Delayed,
		];
	}

	/**
	 * @param list<int> $shipment_ids At most LIMIT.
	 */
	public function change( array $shipment_ids, ShipmentStatus $target, string $reason, ?int $actor_user_id ): ShipmentBulkStatusResult {
		$ids = array_values( array_unique( $shipment_ids ) );

		if ( count( $ids ) > self::LIMIT || ! in_array( $target, self::targets(), true ) ) {
			throw new \InvalidArgumentException( 'Too many shipments, or a status that is not offered in bulk.' );
		}

		$found     = $this->shipments->findByIds( $ids );
		$changed   = 0;
		$unchanged = 0;
		$failures  = [];

		foreach ( $ids as $id ) {
			$shipment = $found[ $id ] ?? null;
			$result   = $this->status->change( $id, $target, ShipmentStatusChangeRequest::staff_normal( $reason, $actor_user_id ) );

			if ( $result->ok ) {
				$result->unchanged ? ++$unchanged : ++$changed;
				continue;
			}

			$message    = 'transition_not_allowed' === $result->code && null !== $shipment
				/* translators: 1: current shipment status, 2: chosen shipment status */
				? sprintf( __( 'it is "%1$s", and "%2$s" is not a next step from there.', 'cetech-woocommerce-delivery-engine' ), $shipment->status->label(), $target->label() )
				: $result->message;
			$failures[] = ( null === $shipment ? '#' . $id : $shipment->shipment_number ) . ': ' . $message;
		}

		return new ShipmentBulkStatusResult( $changed, $unchanged, $failures );
	}
}
