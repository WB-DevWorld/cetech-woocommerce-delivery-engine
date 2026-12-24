<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use WC_Order;

/**
 * Sets a paid order to Completed once everything in it was delivered or collected.
 *
 * Off by default: the administrator decides. It runs on the status changes that staff or an API
 * client record, not on corrections. WooCommerce stamps a paid date on an order that becomes
 * Completed, so an order whose payment is not confirmed is always left to staff.
 */
final class DeliveredOrderCompletionSubscriber {

	public const FLAG = 'enable_complete_order_on_delivery';

	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly CodAwaitingShipmentEvaluator $payment,
		private readonly ShipmentRefundInspector $refunds
	) {
	}

	public function register(): void {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		// After the shipment emails, which listen at 10.
		add_action( ShipmentStatusService::STATUS_RECORDED_ACTION, [ $this, 'handle_status_recorded' ], 20, 2 );
	}

	public function handle_status_recorded( mixed $shipment_id, mixed $status = '' ): void {
		if ( ! in_array( $status, [ ShipmentStatus::Delivered->value, ShipmentStatus::Collected->value ], true ) ) {
			return;
		}

		if ( ! $this->flags->is_enabled( self::FLAG ) || ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			return;
		}

		$shipment = $this->shipments->findById( (int) $shipment_id );
		$order    = null !== $shipment && function_exists( 'wc_get_order' ) ? wc_get_order( $shipment->order_id ) : null;

		if ( ! $order instanceof WC_Order || 'processing' !== $order->get_status() ) {
			return;
		}

		if ( ! $this->payment->has_payment_evidence( $order ) || ! $this->everything_arrived( $order ) ) {
			return;
		}

		$order->update_status(
			'completed',
			__( 'Delivery Engine: everything in this order was delivered or collected.', 'cetech-woocommerce-delivery-engine' )
		);
	}

	/**
	 * Every shipment is closed, and every product line is in a delivered or collected one, apart from
	 * refunded pieces. A line without a shipment, such as a service, keeps the order open for staff.
	 */
	private function everything_arrived( WC_Order $order ): bool {
		$arrived = [];

		foreach ( $this->shipments->findByOrderId( (int) $order->get_id() ) as $shipment ) {
			if ( ! ShipmentStatusTransitionPolicy::is_terminal( $shipment->status ) ) {
				return false;
			}

			if ( ShipmentStatus::Cancelled === $shipment->status ) {
				continue;
			}

			foreach ( $this->shipments->findItems( $shipment->id ) as $item ) {
				$arrived[ $item->order_item_id ] = ( $arrived[ $item->order_item_id ] ?? 0 ) + $item->quantity;
			}
		}

		foreach ( $order->get_items() as $line ) {
			$line_id = (int) $line->get_id();
			$needed  = (int) ceil( (float) $line->get_quantity() ) - $this->refunds->refunded_quantity( $order, $line_id );

			if ( $needed > ( $arrived[ $line_id ] ?? 0 ) ) {
				return false;
			}
		}

		return [] !== $arrived;
	}
}
