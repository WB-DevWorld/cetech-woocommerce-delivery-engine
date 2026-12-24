<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\{FrozenOrderPromiseReader, PromiseDateRangeFormatter};

/**
 * Shipment estimate reconciliation (lane L2a deliverable 3).
 *
 * A shipment created for a delivery group takes the group's frozen promise, in the shared
 * wording, as its original estimate (`eta_original`). Staff updates only move `eta_current`
 * (ShipmentEtaService, COR-032), so they show as a revised estimate beside the original. When
 * nothing was frozen for the group, the planner keeps its M2 estimate text.
 *
 * The quote-packet shipment promises (NativeShipmentPromiseRuntime, ShipmentPromiseService) are
 * unchanged: they exist only for quote-adopted orders (M4), and a placed M3 order has no packet.
 */
final class FrozenShipmentEstimate {

	public function __construct( private FrozenOrderPromiseReader $reader, private PromiseDateRangeFormatter $formatter ) {}

	/** The original estimate text for one group, or $fallback when the group froze no promise. */
	public function original_text( int $order_id, string $delivery_group_id, ?string $fallback ): ?string {
		try {
			$display = $this->reader->for_order( $order_id )[ $delivery_group_id ] ?? null;
			if ( null === $display ) { return $fallback; }
			$text = $this->formatter->format( $display );

			// eta_original is varchar(255).
			return '' === $text || strlen( $text ) > 255 ? $fallback : $text;
		} catch ( \Throwable ) {
			return $fallback;
		}
	}
}
