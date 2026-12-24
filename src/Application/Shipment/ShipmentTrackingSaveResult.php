<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Shipment\Shipment;

final class ShipmentTrackingSaveResult {

	public const NOT_FOUND = 'shipment_not_found';

	public const INVALID = 'invalid_tracking';

	public const PICKUP = 'pickup_has_no_tracking';

	public const CONFLICT = 'concurrent_edit';

	public function __construct(
		public readonly bool $ok,
		public readonly string $message,
		public readonly bool $unchanged = false,
		public readonly ?Shipment $shipment = null,
		public readonly string $code = ''
	) {
	}

	public static function success( Shipment $shipment, string $message, bool $unchanged = false ): self {
		return new self( true, $message, $unchanged, $shipment );
	}

	/** @param string $code One of this class's constants. */
	public static function failure( string $message, string $code ): self {
		return new self( false, $message, false, null, $code );
	}
}
