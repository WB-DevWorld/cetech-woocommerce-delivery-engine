<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

/**
 * The deliveries of one view of the day, in the groups staff work through.
 */
final class DayDeliveries {

	/**
	 * @param array<string, list<DayDeliveryRow>> $groups    Keyed by DayDeliveriesQuery::GROUP_*, empty groups left out.
	 * @param array<int, string>                  $areas     Delivery Areas in this view before the area filter, id => name.
	 * @param bool                                $truncated Whether more deliveries exist than were read.
	 */
	public function __construct(
		public readonly array $groups,
		public readonly array $areas,
		public readonly bool $truncated
	) {
	}

	public function count(): int {
		return array_sum( array_map( 'count', $this->groups ) );
	}
}
