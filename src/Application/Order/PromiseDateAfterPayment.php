<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Order;

use CetechDeliveryEngine\Application\PromiseDates\{FrozenOrderPromiseReader, PaymentDateOptions, PromiseDateProvider, PromiseDateRangeFormatter, PromiseDisplay};

/**
 * Moves the promised date of an order when its payment came too late for it.
 *
 * It is the second exception to the write-once rule of PromiseOrderFreeze, and only for Delivery
 * Options that staff ticked (PaymentDateOptions).
 *
 * - The payment counts from WooCommerce's paid date: the gateway's answer, or the moment staff
 *   confirm a payment by hand. Cash on delivery keeps the date of the order.
 * - A date only moves later, and only when the later payment is the reason: the same rules must
 *   give another date for the time of payment than for the time of the order.
 * - An order that already has a shipment keeps its date.
 * - The customer gets the old and the new date in a note, which WooCommerce emails. It runs before
 *   shipments are made and before the "order received" email, so both hold the new date.
 * - It never throws into a payment.
 */
final class PromiseDateAfterPayment {

	private \Closure $line_snapshots;
	private \Closure $runtime_id;
	private \Closure $on_delivery;
	private \Closure $has_shipment;

	/**
	 * @param callable(): string                                             $runtime_id     The process runtime id (PromiseRuntimeIdentity).
	 * @param callable(string): bool                                         $on_delivery    Whether a payment method collects the money at the door.
	 * @param callable(int): bool                                            $has_shipment   Whether the order already has a shipment.
	 * @param (callable(\WC_Order): list<OrderDeliveryLineSnapshot>)|null    $line_snapshots Only for tests; defaults to the saved line snapshots.
	 */
	public function __construct( private PaymentDateOptions $options, private PromiseDateProvider $provider, private PromiseDateRangeFormatter $formatter, callable $runtime_id, callable $on_delivery, callable $has_shipment, ?callable $line_snapshots = null ) {
		$this->runtime_id     = \Closure::fromCallable( $runtime_id );
		$this->on_delivery    = \Closure::fromCallable( $on_delivery );
		$this->has_shipment   = \Closure::fromCallable( $has_shipment );
		$this->line_snapshots = \Closure::fromCallable( $line_snapshots ?? [ PromiseOrderFreeze::class, 'saved_line_snapshots' ] );
	}

	public function register(): void {
		// Before the shipments (priority 20). The status emails follow after these actions.
		add_action( 'woocommerce_order_status_processing', [ $this, 'on_payment' ], 5, 1 );
		add_action( 'woocommerce_order_status_completed', [ $this, 'on_payment' ], 5, 1 );
		add_action( 'woocommerce_payment_complete', [ $this, 'on_payment' ], 5, 1 );
	}

	public function on_payment( mixed $order_id ): void {
		$this->paid( $order_id );
	}

	/** @return bool True when this call moved a date. */
	public function paid( mixed $order_id ): bool {
		try {
			$ticked = $this->options->ids();
			$order  = [] === $ticked ? null : wc_get_order( (int) $order_id );

			return $order instanceof \WC_Order && $this->move( $order, $ticked );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** @param list<int> $ticked */
	private function move( \WC_Order $order, array $ticked ): bool {
		$placed = $order->get_date_created();
		$paid   = $order->get_date_paid();
		$frozen = PromiseOrderFreezeSnapshot::decode( $order->get_meta( FrozenOrderPromiseReader::META_KEY, true ) );
		if ( null === $frozen || ! $placed instanceof \DateTimeInterface || ! $paid instanceof \DateTimeInterface || $paid <= $placed
			|| ( $this->on_delivery )( (string) $order->get_payment_method() ) || ( $this->has_shipment )( $order->get_id() ) ) {
			return false;
		}

		$lines  = $this->lines_that_wait( $order, $ticked );
		$before = PromiseOrderFreeze::group_promises( $lines, self::utc( $placed ), $this->provider );
		$after  = PromiseOrderFreeze::group_promises( $lines, self::utc( $paid ), $this->provider );
		$groups = $frozen['groups'];
		$moves  = [];
		foreach ( $after as $group => $promise ) {
			$promised = $groups[ $group ] ?? null;
			if ( null === $promised || ! isset( $before[ $group ] ) || self::same( $before[ $group ], $promise ) || $promise->to_date <= $promised->to_date ) {
				continue;
			}
			$groups[ $group ] = $promise;
			$moves[]          = [ $this->formatter->format( $promised ), $this->formatter->format( $promise ) ];
		}
		if ( [] === $moves ) {
			return false;
		}

		$order->update_meta_data( FrozenOrderPromiseReader::META_KEY, PromiseOrderFreezeSnapshot::encode( $groups, ( $this->runtime_id )() ) );
		$order->save_meta_data();
		$this->tell( $order, $moves );

		return true;
	}

	/**
	 * The lines of the delivery groups in which every line has a ticked Delivery Option.
	 *
	 * @param list<int> $ticked
	 * @return list<OrderDeliveryLineSnapshot>
	 */
	private function lines_that_wait( \WC_Order $order, array $ticked ): array {
		$lines = ( $this->line_snapshots )( $order );
		$keeps = [];
		foreach ( $lines as $line ) {
			if ( ! in_array( $line->delivery_offer_id, $ticked, true ) ) {
				$keeps[ (string) $line->delivery_group_id ] = true;
			}
		}

		return array_values( array_filter( $lines, static fn ( OrderDeliveryLineSnapshot $line ): bool => ! isset( $keeps[ (string) $line->delivery_group_id ] ) ) );
	}

	/** @param list<array{0: string, 1: string}> $moves */
	private function tell( \WC_Order $order, array $moves ): void {
		$text = [ __( 'We confirmed your payment after the time limit for the first date, so your delivery date has changed.', 'cetech-woocommerce-delivery-engine' ) ];
		foreach ( $moves as [ $old, $new ] ) {
			/* translators: 1: the first promised date, 2: the new one, each such as "Delivery on Mon 11 Jan" */
			$text[] = sprintf( __( 'Before: %1$s. Now: %2$s.', 'cetech-woocommerce-delivery-engine' ), $old, $new );
		}
		try {
			$order->add_order_note( implode( "\n", $text ), 1 );
		} catch ( \Throwable ) {
			return; // The new date is saved and shows on the order.
		}
	}

	private static function same( PromiseDisplay $one, PromiseDisplay $other ): bool {
		return $one->from_date === $other->from_date && $one->to_date === $other->to_date;
	}

	private static function utc( \DateTimeInterface $time ): \DateTimeImmutable {
		return \DateTimeImmutable::createFromInterface( $time )->setTimezone( new \DateTimeZone( 'UTC' ) );
	}
}
