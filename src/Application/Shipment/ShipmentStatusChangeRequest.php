<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;

final class ShipmentStatusChangeRequest {

	/**
	 * @param string|null $occurred_at When it really happened, as UTC `Y-m-d H:i:s`. Used only for
	 *                                 `delivered`, where null means now, and for `dispatched`,
	 *                                 where null keeps a date staff typed, or else means now.
	 */
	public function __construct(
		public readonly ShipmentStatusChangeMode $mode,
		public readonly ShipmentEventSource $source,
		public readonly string $reason,
		public readonly ?int $actor_user_id,
		public readonly ?string $occurred_at = null
	) {
	}

	public static function staff_normal( string $reason, ?int $actor_user_id, ?string $occurred_at = null ): self {
		return new self( ShipmentStatusChangeMode::Normal, ShipmentEventSource::Staff, $reason, $actor_user_id, $occurred_at );
	}

	public static function staff_correction( string $reason, ?int $actor_user_id ): self {
		return new self( ShipmentStatusChangeMode::Correction, ShipmentEventSource::Staff, $reason, $actor_user_id );
	}

	public static function automatic( ShipmentEventSource $source, string $reason ): self {
		return new self( ShipmentStatusChangeMode::Automatic, $source, $reason, null );
	}
}
