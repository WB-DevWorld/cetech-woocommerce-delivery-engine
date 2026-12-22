<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Pickup;

/** An order cannot hold the collection day the customer was shown. Nothing was reserved. */
final class PickupRefusal extends \RuntimeException {

	public const CHANGED = 'changed';

	/**
	 * @param string                   $reason PickupAvailability::FULL, PickupAvailability::CLOSED or self::CHANGED.
	 * @param PickupCollectionDay|null $day    The day now possible, for self::CHANGED.
	 */
	public function __construct( public readonly int $location_id, public readonly string $reason, public readonly ?PickupCollectionDay $day = null ) {
		parent::__construct( 'The pickup location cannot take this order: ' . $reason );
	}
}
