<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Rider;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\DeliveryContact;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusChangeRequest;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusTransitionPolicy;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Rider\Rider;
use CetechDeliveryEngine\Domain\Rider\RiderDelivery;
use CetechDeliveryEngine\Domain\Rider\RiderStore;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use WC_Order;

/**
 * What a rider sees and may do. Every method takes the rider the link belongs to, and answers for a
 * delivery of someone else exactly as for one that does not exist.
 *
 * Statuses go through ShipmentStatusService, so the allowed steps, history and customer emails are
 * the same as when staff do it. Cash is the rider's own statement: it never touches the order.
 */
final class RiderDeliveryService {

	public const REASONS = [ 'no_answer', 'wrong_address', 'another_day', 'refused', 'other' ];

	public const NOTE_MAX = 300;

	private const READ_LIMIT = 300;

	/** The goods left the shop, so the rider needs the address. */
	private const ON_THE_WAY = [ ShipmentStatus::Dispatched, ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery, ShipmentStatus::FailedAttempt ];

	/** Nothing leaves the shop for an order in one of these WooCommerce statuses. */
	public const DEAD_ORDERS = [ 'cancelled', 'refunded', 'failed', 'trash', 'checkout-draft' ];

	/** @param \Closure(): \DateTimeImmutable $clock Now, in the site's time zone. */
	public function __construct(
		private readonly RiderStore $riders,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentWorkspaceQuery $workspace,
		private readonly ShipmentStatusService $status,
		private readonly CodAwaitingShipmentEvaluator $evidence,
		private readonly \Closure $clock
	) {
	}

	/** @return list<RiderStop> Oldest first within each state; open stops first. */
	public function stops( Rider $rider ): array {
		$records   = $this->riders->deliveries_of( $rider->id, self::READ_LIMIT );
		$shipments = $this->shipments->findByIds( array_keys( $records ) );
		$midnight  = ( $this->clock )()->setTime( 0, 0 )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$wanted    = array_filter(
			$shipments,
			static fn ( Shipment $shipment ): bool => ShipmentStatus::Delivered === $shipment->status
				? (string) $shipment->delivered_at >= $midnight
				: ! $shipment->isPickup() && ! ShipmentStatusTransitionPolicy::is_terminal( $shipment->status ) && ShipmentStatus::ReturnedToStore !== $shipment->status
					// The station has it, so the rider is done.
					&& ! ( ShipmentStatus::InTransit === $shipment->status && StationDeliveryOptions::serves( $shipment ) )
		);
		ksort( $wanted );
		$orders = $this->workspace->orders_for( array_values( $wanted ) );
		$items  = $this->shipments->findItemsByShipmentIds( array_keys( $wanted ) );
		$stops  = [ RiderStop::OPEN => [], RiderStop::CALLED_OFF => [], RiderStop::WAITING => [], RiderStop::DONE => [] ];

		foreach ( $wanted as $id => $shipment ) {
			$order  = $orders[ $shipment->order_id ] ?? null;
			$number = $this->workspace->order_number( $shipment, $order );
			$state  = self::state( $shipment, $order );
			if ( RiderStop::OPEN !== $state || null === $order ) {
				$stops[ $state ][] = new RiderStop( $state, $shipment, $records[ $id ], $number );
				continue;
			}
			$siblings          = $this->deliveries_of_order( $shipment->order_id );
			$stops[ $state ][] = new RiderStop( $state, $shipment, $records[ $id ], $number, DeliveryContact::from_order( $order ), $this->payment( $order, $shipment->id, $siblings ), $items[ $id ] ?? [], count( $siblings ) > 1 );
		}

		return array_merge( ...array_values( $stops ) );
	}

	/** What the rider still has to bring to the shop, per currency. @return array<string, float> */
	public function cash_held( Rider $rider ): array {
		$sum = [];
		foreach ( $this->riders->cash_held( $rider->id ) as $record ) {
			$sum[ $record->currency_code ] = ( $sum[ $record->currency_code ] ?? 0.0 ) + $record->cash_held();
		}

		return array_filter( $sum );
	}

	public function start( Rider $rider, int $shipment_id ): RiderActionResult {
		$shipment = $this->own( $rider, $shipment_id );
		if ( null === $shipment ) {
			return RiderActionResult::NotYours;
		}
		if ( RiderStop::OPEN !== self::state( $shipment, $this->order( $shipment ) ) ) {
			return RiderActionResult::NotPossible;
		}

		return $this->move( $rider, $shipment, ShipmentStatus::OutForDelivery, __( 'on the way to the customer', 'cetech-woocommerce-delivery-engine' ), RiderActionResult::Started );
	}

	/** The rider gave the parcel to the station. The customer does not have it yet. */
	public function at_station( Rider $rider, int $shipment_id ): RiderActionResult {
		$shipment = $this->own( $rider, $shipment_id );
		if ( null === $shipment ) {
			return RiderActionResult::NotYours;
		}
		if ( ! StationDeliveryOptions::serves( $shipment ) || RiderStop::OPEN !== self::state( $shipment, $this->order( $shipment ) ) ) {
			return RiderActionResult::NotPossible;
		}

		return $this->move( $rider, $shipment, ShipmentStatus::InTransit, __( 'gave it to the station', 'cetech-woocommerce-delivery-engine' ), RiderActionResult::AtStation );
	}

	/**
	 * @param string $amount   What the rider typed. Ignored when there is nothing to collect.
	 * @param string $seen_due The amount due that was on the rider's screen, so an old screen can't hide a change.
	 */
	public function delivered( Rider $rider, int $shipment_id, string $amount, string $seen_due ): RiderActionResult {
		$shipment = $this->own( $rider, $shipment_id );
		if ( null === $shipment ) {
			return RiderActionResult::NotYours;
		}
		if ( ShipmentStatus::Delivered === $shipment->status ) {
			// A second tap, or a page that was still open. The first record stays as it is.
			return RiderActionResult::Delivered;
		}
		$order = $this->order( $shipment );
		if ( null === $order || RiderStop::OPEN !== self::state( $shipment, $order ) || ! ShipmentStatusTransitionPolicy::allows_normal( $shipment->status, ShipmentStatus::Delivered, $shipment->fulfilment_choice ) ) {
			return RiderActionResult::NotPossible;
		}
		$payment = $this->payment( $order, $shipment->id, $this->deliveries_of_order( $shipment->order_id ) );
		if ( RiderPayment::ASK_SHOP === $payment->state ) {
			return RiderActionResult::AskShop;
		}
		if ( self::decimal( $payment->due ) !== $seen_due ) {
			return RiderActionResult::AmountChanged;
		}
		if ( ! $payment->must_collect() ) {
			return $this->move( $rider, $shipment, ShipmentStatus::Delivered, __( 'delivered, nothing to collect', 'cetech-woocommerce-delivery-engine' ), RiderActionResult::Delivered );
		}

		$collected = self::parse_amount( $amount );
		if ( null === $collected ) {
			return RiderActionResult::AmountMissing;
		}
		if ( $collected > $payment->due ) {
			return RiderActionResult::AmountTooHigh;
		}
		// Cash first: if the status can't be saved the record is taken back, and nothing is lost in between.
		if ( ! $this->riders->record_cash( $shipment->id, $rider->id, $payment->currency, self::decimal( $payment->due ), self::decimal( $collected ) ) ) {
			return RiderActionResult::NotSaved;
		}
		/* translators: 1: amount the rider collected, 2: amount that was due, 3: currency code */
		$what   = sprintf( __( 'delivered, collected %1$s of %2$s %3$s in cash', 'cetech-woocommerce-delivery-engine' ), self::decimal( $collected ), self::decimal( $payment->due ), $payment->currency );
		$result = RiderActionResult::NotSaved;
		try {
			$result = $this->move( $rider, $shipment, ShipmentStatus::Delivered, $what, RiderActionResult::Delivered );
		} finally {
			if ( ! $result->ok() && ShipmentStatus::Delivered !== $this->shipments->findById( $shipment->id )?->status ) {
				$this->riders->clear_cash( $shipment->id, $rider->id );
			}
		}

		return $result;
	}

	public function failed( Rider $rider, int $shipment_id, string $reason, string $note ): RiderActionResult {
		$shipment = $this->own( $rider, $shipment_id );
		if ( null === $shipment ) {
			return RiderActionResult::NotYours;
		}
		$note = mb_substr( trim( sanitize_textarea_field( $note ) ), 0, self::NOTE_MAX );
		if ( ! in_array( $reason, self::REASONS, true ) || ( 'other' === $reason && '' === $note ) ) {
			return RiderActionResult::ReasonMissing;
		}
		if ( RiderStop::OPEN !== self::state( $shipment, $this->order( $shipment ) ) ) {
			return RiderActionResult::NotPossible;
		}

		return $this->move( $rider, $shipment, ShipmentStatus::FailedAttempt, trim( self::reason_label( $reason ) . '. ' . $note ), RiderActionResult::Failed );
	}

	public static function reason_label( string $reason ): string {
		return match ( $reason ) {
			'no_answer'     => __( 'Customer did not answer', 'cetech-woocommerce-delivery-engine' ),
			'wrong_address' => __( 'Address is wrong or not found', 'cetech-woocommerce-delivery-engine' ),
			'another_day'   => __( 'Customer wants another day', 'cetech-woocommerce-delivery-engine' ),
			'refused'       => __( 'Customer refused the order', 'cetech-woocommerce-delivery-engine' ),
			default         => __( 'Something else', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	/**
	 * What is still to collect for the whole order. Cash that riders already recorded for its other
	 * deliveries counts, and so does cash for this one once the shop has received it.
	 *
	 * @param array<int, RiderDelivery|null> $siblings Every delivery of the order, with its rider record.
	 */
	public function payment( WC_Order $order, int $shipment_id, array $siblings ): RiderPayment {
		$currency = (string) $order->get_currency();
		$goods    = $this->evidence->has_payment_evidence( $order ) ? 0.0 : max( 0.0, (float) $order->get_total() - (float) $order->get_total_refunded() );
		if ( $goods > 0 && ! $this->evidence->is_cash_on_delivery( $order ) ) {
			return new RiderPayment( RiderPayment::ASK_SHOP, 0.0, $currency );
		}
		// A delivery fee agreed after the order is in an order of its own and is collected at the door too.
		$open = $goods + FeeArrangementStore::fee_to_collect( $order );
		foreach ( $siblings as $id => $record ) {
			if ( null !== $record && ( $id !== $shipment_id || null !== $record->handed_in_at ) ) {
				$open -= (float) $record->cash_collected;
			}
		}
		$open = round( $open, 2 );

		return $open > 0 ? new RiderPayment( RiderPayment::COLLECT, $open, $currency ) : new RiderPayment( RiderPayment::PAID, 0.0, $currency );
	}

	/** @return array<int, RiderDelivery|null> Keyed by shipment id; null for one without a rider. */
	public function deliveries_of_order( int $order_id ): array {
		$ids = [];
		foreach ( $this->shipments->findByOrderId( $order_id ) as $shipment ) {
			if ( ! $shipment->isPickup() && ShipmentStatus::Cancelled !== $shipment->status ) {
				$ids[ $shipment->id ] = null;
			}
		}

		return array_replace( $ids, $this->riders->deliveries( array_keys( $ids ) ) );
	}

	/**
	 * "1,200", "1 200.50", "1200.5" and "1200,50" are amounts; anything else is not. A space counts only
	 * between thousands: "12 50" may mean 12.50, so it is refused and never read as 1250.
	 */
	public static function parse_amount( string $typed ): ?float {
		$text = (string) preg_replace( '/\A[\s\x{00A0}\x{202F}]+|[\s\x{00A0}\x{202F}]+\z/u', '', $typed );
		if ( 1 === preg_match( '/\A[0-9]{1,3}(,[0-9]{3})+(\.[0-9]{1,2})?\z/D', $text ) ) {
			$text = str_replace( ',', '', $text );
		} elseif ( 1 === preg_match( '/\A[0-9]{1,3}([ \x{00A0}\x{202F}][0-9]{3})+([.,][0-9]{1,2})?\z/Du', $text ) ) {
			$text = (string) preg_replace( '/[ \x{00A0}\x{202F}]/u', '', $text );
		}
		if ( 1 !== preg_match( '/\A[0-9]{1,9}([.,][0-9]{1,2})?\z/D', $text ) ) {
			return null;
		}

		return (float) str_replace( ',', '.', $text );
	}

	public static function decimal( float $amount ): string {
		return number_format( $amount, 2, '.', '' );
	}

	private static function state( Shipment $shipment, ?WC_Order $order ): string {
		if ( ShipmentStatus::Delivered === $shipment->status ) {
			return RiderStop::DONE;
		}
		if ( null === $order || in_array( $order->get_status(), self::DEAD_ORDERS, true ) ) {
			return RiderStop::CALLED_OFF;
		}

		return in_array( $shipment->status, self::ON_THE_WAY, true ) ? RiderStop::OPEN : RiderStop::WAITING;
	}

	private function own( Rider $rider, int $shipment_id ): ?Shipment {
		if ( $shipment_id <= 0 || $rider->id !== $this->riders->delivery( $shipment_id )?->rider_id ) {
			return null;
		}
		$shipment = $this->shipments->findById( $shipment_id );

		return null === $shipment || $shipment->isPickup() ? null : $shipment;
	}

	private function order( Shipment $shipment ): ?WC_Order {
		return $this->workspace->orders_for( [ $shipment ] )[ $shipment->order_id ] ?? null;
	}

	private function move( Rider $rider, Shipment $shipment, ShipmentStatus $target, string $what, RiderActionResult $success ): RiderActionResult {
		/* translators: 1: rider's name, 2: what the rider recorded */
		$note   = sprintf( __( 'Rider %1$s: %2$s', 'cetech-woocommerce-delivery-engine' ), $rider->name, $what );
		$result = $this->status->change( $shipment->id, $target, ShipmentStatusChangeRequest::staff_normal( $note, null ) );
		if ( $result->ok ) {
			return $success;
		}
		// Someone else may have saved the very same step a moment earlier.
		if ( $target === $this->shipments->findById( $shipment->id )?->status ) {
			return $success;
		}

		return 'concurrent_edit' === $result->code ? RiderActionResult::NotSaved : RiderActionResult::NotPossible;
	}
}
