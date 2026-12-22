<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use WC_Order;

/**
 * Decides when a Cash on Delivery order is an actionable fulfilment task.
 *
 * Never treats WC_Order::is_paid() as payment confirmation.
 * Never creates shipments.
 */
final class CodAwaitingShipmentEvaluator {

	/** @var list<string> */
	private const INELIGIBLE_STATUSES = [
		'cancelled',
		'refunded',
		'failed',
		'trash',
		'checkout-draft',
	];

	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly HistoricalOrderShipmentContextFactory $context_factory,
		private readonly HistoricalShipmentPlanner $planner,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly CodAwaitingShipmentStore $store,
		private readonly CashOnDeliveryGateways $gateways = new CashOnDeliveryGateways()
	) {
	}

	public function sync( WC_Order $order ): void {
		if ( $this->should_await_manual_creation( $order ) ) {
			$this->store->mark_awaiting( $order );

			return;
		}

		if ( $this->store->is_indexed( $order ) ) {
			$this->store->mark_cleared( $order );
		}
	}

	public function should_await_manual_creation( WC_Order $order ): bool {
		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			return false;
		}

		if ( (int) $order->get_id() <= 0 ) {
			return false;
		}

		if ( ! $this->is_cash_on_delivery( $order ) ) {
			return false;
		}

		if ( $this->is_ineligible_status( $order ) ) {
			return false;
		}

		if ( $this->has_payment_evidence( $order ) ) {
			return false;
		}

		$context = $this->context_factory->from_order( $order );

		if ( ! $context->has_delivery_engine_snapshot() ) {
			return false;
		}

		$plan_result = $this->planner->plan( $context );

		if ( ! $plan_result->ok || [] === $plan_result->plans ) {
			return false;
		}

		foreach ( $plan_result->plans as $plan ) {
			$existing = $this->shipments->findByOrderAndGroup( $plan->order_id, $plan->delivery_group_id );

			// COR-031: a parent-only or wrong-item aggregate is not a created shipment; the task stays visible.
			if ( null === $existing || ! $this->shipments->aggregateIsComplete( $existing->id, $plan->shipment_items() ) ) {
				return true;
			}
		}

		return false;
	}

	public function is_cash_on_delivery( WC_Order $order ): bool {
		if ( ! method_exists( $order, 'get_payment_method' ) ) {
			return false;
		}

		return $this->gateways->includes( (string) $order->get_payment_method() );
	}

	public function is_ineligible_status( WC_Order $order ): bool {
		return in_array( $this->status( $order ), self::INELIGIBLE_STATUSES, true );
	}

	private function status( WC_Order $order ): string {
		$status = method_exists( $order, 'get_status' ) ? (string) $order->get_status() : '';

		return str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}

	/**
	 * Whether the paid date really means the customer has paid.
	 *
	 * WooCommerce stamps a paid date on any order that reaches Processing, except
	 * for its own `cod` method. For every other door-payment method that date only
	 * counts once the order is Completed. Money confirmed earlier still arrives
	 * through woocommerce_payment_complete, which does not depend on this check.
	 */
	public function has_payment_evidence( WC_Order $order ): bool {
		if ( ! $this->has_persisted_paid_date( $order ) ) {
			return false;
		}

		if ( ! $this->is_cash_on_delivery( $order ) || $this->gateways->is_core( (string) $order->get_payment_method() ) ) {
			return true;
		}

		return 'completed' === $this->status( $order );
	}

	public function has_persisted_paid_date( WC_Order $order ): bool {
		if ( ! method_exists( $order, 'get_date_paid' ) ) {
			return false;
		}

		$paid = $order->get_date_paid();

		if ( $paid instanceof \DateTimeInterface ) {
			return $paid->getTimestamp() > 0;
		}

		if ( is_numeric( $paid ) ) {
			return (int) $paid > 0;
		}

		if ( ! is_string( $paid ) ) {
			return false;
		}

		$trimmed = trim( $paid );

		if ( '' === $trimmed || '0' === $trimmed || '0000-00-00 00:00:00' === $trimmed ) {
			return false;
		}

		$timestamp = strtotime( $trimmed );

		return false !== $timestamp && $timestamp > 0;
	}

	public function payment_method_label( WC_Order $order ): string {
		$method = method_exists( $order, 'get_payment_method' ) ? trim( (string) $order->get_payment_method() ) : '';

		if ( $this->gateways->is_core( $method ) ) {
			return __( 'Cash on Delivery', 'cetech-woocommerce-delivery-engine' );
		}

		if ( method_exists( $order, 'get_payment_method_title' ) ) {
			$title = trim( (string) $order->get_payment_method_title() );

			if ( '' !== $title ) {
				return $title;
			}
		}

		return '' !== $method ? $method : __( 'Payment method unavailable', 'cetech-woocommerce-delivery-engine' );
	}
}
