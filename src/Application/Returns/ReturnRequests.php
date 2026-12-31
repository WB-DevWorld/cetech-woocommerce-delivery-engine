<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Returns;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use WC_Order;

/**
 * Whether and for what a customer may ask for a return without calling the shop.
 *
 * Only for goods the customer received, while the days of the order's own policy last. In every other
 * case the shop may still accept a return, but then the customer has to speak to somebody.
 * Whoever calls this has checked that the visitor may see the order.
 */
final class ReturnRequests {

	/** With one order, refused ones included. After that the customer calls. */
	public const MAX_PER_ORDER = 5;

	private const CLOSED_ORDERS = [ 'pending', 'failed', 'cancelled', 'refunded', 'trash' ];

	/** @param \Closure(): \DateTimeImmutable $clock */
	public function __construct(
		private readonly ReturnService $service,
		private readonly ReturnStore $returns,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ReturnPolicyHistory $policies,
		private readonly \Closure $clock,
		private readonly ReturnChoices $choices = new ReturnChoices()
	) {
	}

	/** @return array<int, array<int, array{name: string, left: int}>> By shipment: what the customer may ask to return now, by order item. */
	public function open( WC_Order $order ): array {
		$policy = $this->policies->for_order( $order );
		if ( $policy->days < 1 || in_array( $order->get_status(), self::CLOSED_ORDERS, true ) || [] === $this->reasons( $order ) ) {
			return [];
		}
		$waiting = [];
		$asked   = 0;
		foreach ( $this->returns->for_order( $order->get_id() ) as $return ) {
			$asked += $return->is_from_customer() ? 1 : 0;
			if ( ReturnStatus::Requested === $return->status ) {
				$waiting[ $return->shipment_id ] = true;
			}
		}
		if ( $asked >= self::MAX_PER_ORDER ) {
			return [];
		}
		$out = [];
		foreach ( $this->shipments->findByOrderId( $order->get_id() ) as $shipment ) {
			$left = isset( $waiting[ $shipment->id ] ) || ! $this->is_in_time( $shipment, $policy ) ? [] : $this->service->returnable( $shipment );
			if ( [] !== $left ) {
				$out[ $shipment->id ] = $left;
			}
		}

		return $out;
	}

	/** @return array<string, string> Key of the reason => the words the customer chooses. */
	public function reasons( WC_Order $order ): array {
		return $this->choices->for_customers( $this->policies->for_order( $order )->change_of_mind );
	}

	/** @param array<int, int> $quantities Order item id => how many. */
	public function ask( WC_Order $order, int $shipment_id, string $reason, array $quantities, string $words ): GoodsReturn {
		$left = $this->open( $order )[ $shipment_id ] ?? throw new ReturnRefused( ReturnRefused::NOT_POSSIBLE );
		if ( ! isset( $this->reasons( $order )[ $reason ] ) ) {
			throw new ReturnRefused( ReturnRefused::INCOMPLETE );
		}
		foreach ( $quantities as $item_id => $quantity ) {
			if ( $quantity > ( $left[ $item_id ]['left'] ?? 0 ) ) {
				throw new ReturnRefused( ReturnRefused::TOO_MANY );
			}
		}

		return $this->service->ask( $order, $shipment_id, $reason, $this->policies->for_order( $order )->payer_for( $this->choices->reason_kind( $reason ) ), $quantities, $words );
	}

	private function is_in_time( Shipment $shipment, ReturnPolicy $policy ): bool {
		if ( ! in_array( $shipment->status, [ ShipmentStatus::Delivered, ShipmentStatus::Collected ], true ) ) {
			return false;
		}
		$last = $this->service->customer_received_at( $shipment );
		$last = null === $last ? null : $policy->last_day( $last->setTimezone( wp_timezone() ) );

		return null !== $last && $last->format( 'Y-m-d' ) >= ( $this->clock )()->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}
}
