<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\FeeAfterOrder;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\Shipment\CashOnDeliveryGateways;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangementRefused as Refused;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeStatus;
use CetechDeliveryEngine\Support\Logger;
use WC_Order;

/**
 * Every step of agreeing a delivery fee: staff offer it, the customer accepts it or collects.
 *
 * Steps for one order run one at a time and read the order fresh, so two clicks, or a click and a
 * payment, can never both win. It never refunds anything: where money may have to go back, it leaves
 * a note on the order for staff.
 */
final class FeeAfterOrderService {

	/** Fired after staff offered a fee: order id, offer number. */
	public const OFFERED_ACTION = 'cetech_de_delivery_fee_offered';

	/** Fired after an answer: order id, FeeStatus value, who answered. */
	public const ANSWERED_ACTION = 'cetech_de_delivery_fee_answered';

	/** In these the products are not bought (yet), or not any more. */
	public const NO_OFFER_STATUSES = [ 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'checkout-draft' ];

	private const LOCK_SECONDS = 8;

	/**
	 * @param \Closure(WC_Order): void $release Lets the shipment code look at the order again.
	 * @param \Closure(): list<array{id: int, name: string, address: string}> $pickup_places
	 */
	public function __construct(
		private readonly FeeOrderFactory $fee_orders,
		private readonly CashOnDeliveryGateways $cash_on_delivery,
		private readonly AuditLogRepositoryInterface $audit,
		private readonly Logger $logger,
		private readonly \Closure $release,
		private readonly \Closure $pickup_places
	) {
	}

	/** @return list<array{id: int, name: string, address: string}> */
	public function pickup_places(): array {
		return ( $this->pickup_places )();
	}

	/** Called for every placed order. A customer who comes back and chooses a priced delivery needs no agreement. */
	public function start( WC_Order $order ): void {
		$arrangement = FeeArrangementStore::read( $order );

		if ( ! FeeArrangementStore::applies_to( $order ) ) {
			if ( FeeStatus::WaitingForOffer === $arrangement?->status ) {
				FeeArrangementStore::forget( $order );
			}

			return;
		}

		if ( null === $arrangement ) {
			FeeArrangementStore::write( $order, FeeArrangement::start( time() ) );
			$order->add_order_note( __( 'The delivery fee is still to be agreed. Send the customer a fee under Delivery Engine → Delivery Fees.', 'cetech-woocommerce-delivery-engine' ) );
		}
	}

	public function offer( int $order_id, string $amount, string $note, int $valid_days, string $by ): FeeArrangement {
		$arrangement = $this->locked(
			$order_id,
			function ( WC_Order $order, FeeArrangement $now ) use ( $amount, $note, $valid_days, $by ): FeeArrangement {
				if ( $order->has_status( self::NO_OFFER_STATUSES ) ) {
					throw new Refused( Refused::NOT_ALLOWED );
				}

				// A fee the shop cannot charge exactly would be shown and paid as another amount.
				if ( is_numeric( $amount ) && 0.0 !== round( (float) $amount - round( (float) $amount, wc_get_price_decimals() ), 6 ) ) {
					throw new Refused( Refused::BAD_AMOUNT );
				}

				$until = $valid_days > 0 ? time() + $valid_days * DAY_IN_SECONDS : null;
				$next  = $now->offer( $amount, $note, $until, time(), $by );
				FeeArrangementStore::write( $order, $next );
				/* translators: %s: amount */
				$order->add_order_note( sprintf( __( 'Delivery fee sent to the customer: %s.', 'cetech-woocommerce-delivery-engine' ), self::price( $order, $amount ) ) );

				return $next;
			}
		);
		$this->record( 'delivery_fee_offered', $order_id, $arrangement );
		do_action( self::OFFERED_ACTION, $order_id, $arrangement->offer_number );

		return $arrangement;
	}

	/** Returns the order that has to be paid now, or null when nothing has to be paid online. */
	public function accept( int $order_id, int $offer_number, string $by ): ?WC_Order {
		$repeated    = false;
		$arrangement = $this->locked(
			$order_id,
			function ( WC_Order $order, FeeArrangement $now ) use ( $offer_number, $by, &$repeated ): FeeArrangement {
				// A second click, or a customer who comes back to pay: the same answer, the same fee order.
				if ( $offer_number === $now->offer_number && in_array( $now->status, [ FeeStatus::Accepted, FeeStatus::Settled ], true ) ) {
					$repeated = true;

					return $now;
				}

				if ( $order->has_status( self::NO_OFFER_STATUSES ) ) {
					throw new Refused( Refused::NOT_ALLOWED );
				}

				$next = $now->accept( $offer_number, time(), $by );

				if ( $next->is_free() ) {
					$next = $next->settle( time(), $by );
				} else {
					$at_the_door = null === $order->get_date_paid() && $this->cash_on_delivery->includes( (string) $order->get_payment_method() );
					$fee_order   = $this->fee_orders->create( $order, (string) $next->amount, $at_the_door );
					$next        = $next->with_fee_order( $fee_order->get_id() );
					$next        = $at_the_door ? $next->settle( time(), $by ) : $next;
				}

				FeeArrangementStore::write( $order, $next );
				$order->add_order_note( $this->accepted_note( $order, $next ) );

				return $next;
			}
		);

		if ( ! $repeated ) {
			$this->answered( $order_id, $arrangement, $by );
		}

		$fee_order = FeeStatus::Accepted === $arrangement->status ? wc_get_order( $arrangement->fee_order_id ) : null;

		return $fee_order instanceof WC_Order && $fee_order->needs_payment() ? $fee_order : null;
	}

	public function collect( int $order_id, int $pickup_location_id, string $by ): FeeArrangement {
		$place = current( array_filter( $this->pickup_places(), static fn ( array $place ): bool => $place['id'] === $pickup_location_id ) );

		if ( false === $place ) {
			throw new Refused( Refused::NO_PLACE );
		}

		/* translators: %s: pickup location */
		return $this->refuse_delivery( $order_id, $by, static fn ( FeeArrangement $now ): FeeArrangement => $now->collect( $place, time(), $by ), sprintf( __( 'No delivery: the customer collects this order at %s.', 'cetech-woocommerce-delivery-engine' ), $place['name'] ) );
	}

	public function decline( int $order_id, string $by ): FeeArrangement {
		if ( FeeArrangement::BY_CUSTOMER === $by && ! FeeAfterOrderSettings::load()->decline_rule->allows_declining() ) {
			throw new Refused( Refused::NOT_ALLOWED );
		}

		return $this->refuse_delivery( $order_id, $by, static fn ( FeeArrangement $now ): FeeArrangement => $now->decline( time(), $by ), __( 'The customer wants neither the delivery nor to collect. Nothing was cancelled or refunded: please decide and contact the customer.', 'cetech-woocommerce-delivery-engine' ) );
	}

	/** WooCommerce changed the status of any order. */
	public function order_changed( WC_Order $order ): void {
		$main_order_id = FeeArrangementStore::main_order_id( $order );

		if ( $main_order_id > 0 ) {
			$this->fee_order_changed( $main_order_id, $order );
		} elseif ( null !== FeeArrangementStore::read( $order ) ) {
			$this->main_order_changed( $order );
		}
	}

	/** The arrangement of an order, after repairing a payment that could not be followed when it arrived. */
	public function current( WC_Order $order ): ?FeeArrangement {
		$arrangement = FeeArrangementStore::read( $order );
		$fee_order   = FeeStatus::Accepted === $arrangement?->status && $arrangement->fee_order_id > 0 ? wc_get_order( $arrangement->fee_order_id ) : null;

		if ( ! $fee_order instanceof WC_Order || ! $fee_order->is_paid() ) {
			return $arrangement;
		}

		try {
			$this->order_changed( $fee_order );
		} catch ( Refused ) {
			return $arrangement;
		}

		$fresh = wc_get_order( $order->get_id() );

		return $fresh instanceof WC_Order ? FeeArrangementStore::read( $fresh ) : $arrangement;
	}

	private function fee_order_changed( int $main_order_id, WC_Order $fee_order ): void {
		$paid      = null !== $fee_order->get_date_paid() && $fee_order->has_status( wc_get_is_paid_statuses() );
		$cancelled = $fee_order->has_status( 'cancelled' );

		if ( ! $paid && ! $cancelled ) {
			return;
		}

		$settled = false;
		$this->locked(
			$main_order_id,
			function ( WC_Order $order, FeeArrangement $now ) use ( $fee_order, $paid, &$settled ): FeeArrangement {
				$is_current = $now->fee_order_id === $fee_order->get_id();

				if ( $is_current && FeeStatus::Accepted === $now->status ) {
					$next    = $paid ? $now->settle( time(), 'woocommerce' ) : $now->withdraw_acceptance( time(), 'woocommerce' );
					$settled = $paid;
					FeeArrangementStore::write( $order, $next );
					$order->add_order_note( $paid ? __( 'The delivery fee is paid. The delivery can go out.', 'cetech-woocommerce-delivery-engine' ) : __( 'The delivery fee order was cancelled before it was paid. The customer can answer again.', 'cetech-woocommerce-delivery-engine' ) );

					return $next;
				}

				if ( $paid && ! ( $is_current && FeeStatus::Settled === $now->status ) ) {
					/* translators: %s: order number */
					$order->add_order_note( sprintf( __( 'Delivery fee order %s was paid although no fee is due any more. Check whether it has to be refunded.', 'cetech-woocommerce-delivery-engine' ), $fee_order->get_order_number() ) );
				}

				return $now;
			}
		);

		if ( $settled ) {
			$this->answered( $main_order_id, null, 'woocommerce' );
		}
	}

	private function main_order_changed( WC_Order $order ): void {
		// Paid at the door: when staff complete the order, the fee was collected with it.
		if ( $order->has_status( 'completed' ) ) {
			$arrangement = FeeArrangementStore::read( $order );
			$fee_order   = FeeStatus::Settled === $arrangement?->status && $arrangement->fee_order_id > 0 ? wc_get_order( $arrangement->fee_order_id ) : null;

			if ( $fee_order instanceof WC_Order && $fee_order->has_status( 'on-hold' ) && $this->cash_on_delivery->includes( (string) $fee_order->get_payment_method() ) ) {
				$fee_order->update_status( 'completed', __( 'Collected together with the goods.', 'cetech-woocommerce-delivery-engine' ) );
			}

			return;
		}

		if ( ! $order->has_status( [ 'cancelled', 'refunded' ] ) ) {
			return;
		}

		$unpaid = 0;
		$this->locked(
			$order->get_id(),
			static function ( WC_Order $order, FeeArrangement $now ) use ( &$unpaid ): FeeArrangement {
				$fee_order = $now->fee_order_id > 0 ? wc_get_order( $now->fee_order_id ) : null;

				if ( $fee_order instanceof WC_Order && null !== $fee_order->get_date_paid() && ! $fee_order->has_status( [ 'cancelled', 'refunded' ] ) ) {
					/* translators: %s: order number */
					$order->add_order_note( sprintf( __( 'The delivery fee was paid in order %s and is not refunded by itself. Decide whether it goes back too.', 'cetech-woocommerce-delivery-engine' ), $fee_order->get_order_number() ) );
				} elseif ( $fee_order instanceof WC_Order ) {
					$unpaid = $fee_order->get_id();
				}

				// A settled or collected agreement stays as it is, in case the order comes back.
				if ( in_array( $now->status, [ FeeStatus::Settled, FeeStatus::Collecting, FeeStatus::Closed ], true ) ) {
					return $now;
				}

				$next = $now->close( time(), 'woocommerce' );
				FeeArrangementStore::write( $order, $next );

				return $next;
			}
		);
		$this->cancel_fee_order( $unpaid );
	}

	/** @param callable(FeeArrangement): FeeArrangement $step */
	private function refuse_delivery( int $order_id, string $by, callable $step, string $note ): FeeArrangement {
		$fee_order_id = 0;
		$arrangement  = $this->locked(
			$order_id,
			static function ( WC_Order $order, FeeArrangement $now ) use ( $step, $note, &$fee_order_id ): FeeArrangement {
				if ( $order->has_status( [ 'cancelled', 'refunded', 'trash' ] ) ) {
					throw new Refused( Refused::NOT_ALLOWED );
				}

				$fee_order = $now->fee_order_id > 0 ? wc_get_order( $now->fee_order_id ) : null;

				// Paid, or a payment is on its way, such as a bank transfer.
				if ( FeeStatus::Accepted === $now->status && $fee_order instanceof WC_Order && ! $fee_order->has_status( [ 'pending', 'failed', 'cancelled' ] ) ) {
					throw new Refused( Refused::ALREADY_PAID );
				}

				$fee_order_id = $now->fee_order_id;
				$next         = $step( $now );
				FeeArrangementStore::write( $order, $next );
				$order->add_order_note( $note );

				return $next;
			}
		);
		$this->cancel_fee_order( $fee_order_id );
		$this->answered( $order_id, $arrangement, $by );

		return $arrangement;
	}

	private function cancel_fee_order( int $fee_order_id ): void {
		$fee_order = $fee_order_id > 0 ? wc_get_order( $fee_order_id ) : null;

		if ( $fee_order instanceof WC_Order && null === $fee_order->get_date_paid() && $fee_order->has_status( [ 'pending', 'failed', 'on-hold' ] ) ) {
			$fee_order->update_status( 'cancelled', __( 'This delivery fee is no longer due.', 'cetech-woocommerce-delivery-engine' ) );
		}
	}

	private function answered( int $order_id, ?FeeArrangement $arrangement, string $by ): void {
		$order       = wc_get_order( $order_id );
		$arrangement ??= $order instanceof WC_Order ? FeeArrangementStore::read( $order ) : null;

		if ( ! $order instanceof WC_Order || null === $arrangement ) {
			return;
		}

		$this->record( 'delivery_fee_answered', $order_id, $arrangement );

		try {
			( $this->release )( $order );
		} catch ( \Throwable $error ) {
			// The answer is saved. Staff can still create the shipment by hand.
			$this->logger->error( 'The shipment could not be prepared after a delivery fee answer.', [ 'order_id' => $order_id, 'error' => $error->getMessage() ] );
		}

		do_action( self::ANSWERED_ACTION, $order_id, $arrangement->status->value, $by );
	}

	private function accepted_note( WC_Order $order, FeeArrangement $arrangement ): string {
		if ( $arrangement->fee_order_id < 1 ) {
			return __( 'The customer accepted the delivery. There is nothing to pay for it.', 'cetech-woocommerce-delivery-engine' );
		}

		return sprintf(
			FeeStatus::Settled === $arrangement->status
				/* translators: 1: amount, 2: order number */
				? __( 'The customer accepted the delivery fee of %1$s and pays it together with the goods. It is in order %2$s.', 'cetech-woocommerce-delivery-engine' )
				/* translators: 1: amount, 2: order number */
				: __( 'The customer accepted the delivery fee of %1$s. It has to be paid in order %2$s before the delivery goes out.', 'cetech-woocommerce-delivery-engine' ),
			self::price( $order, (string) $arrangement->amount ),
			(string) $arrangement->fee_order_id
		);
	}

	private function record( string $action, int $order_id, FeeArrangement $arrangement ): void {
		$this->audit->append(
			[
				'action'      => $action,
				'entity_type' => 'order',
				'entity_id'   => $order_id,
				'new_value'   => [
					'status'       => $arrangement->status->value,
					'offer_number' => $arrangement->offer_number,
					'amount'       => $arrangement->amount,
					'fee_order_id' => $arrangement->fee_order_id,
				],
			]
		);
	}

	/** What stands where the order would name its delivery price. Empty while nothing is agreed. */
	public static function agreed_text( WC_Order $order, FeeArrangement $arrangement ): string {
		switch ( $arrangement->status ) {
			case FeeStatus::Collecting:
				/* translators: %s: pickup location */
				return sprintf( __( 'Collect at %s', 'cetech-woocommerce-delivery-engine' ), (string) ( $arrangement->pickup['name'] ?? '' ) );
			case FeeStatus::Settled:
				return $arrangement->is_free()
					? __( 'Free delivery', 'cetech-woocommerce-delivery-engine' )
					/* translators: 1: amount, 2: order number */
					: sprintf( __( 'Delivery fee of %1$s, in order %2$s', 'cetech-woocommerce-delivery-engine' ), self::price( $order, (string) $arrangement->amount ), (string) $arrangement->fee_order_id );
			default:
				return '';
		}
	}

	public static function price( WC_Order $order, string $amount ): string {
		return html_entity_decode( wp_strip_all_tags( ShopCurrency::price_html( (float) $amount, $order->get_currency() ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * @param callable(WC_Order, FeeArrangement): FeeArrangement $step
	 */
	private function locked( int $order_id, callable $step ): FeeArrangement {
		global $wpdb;

		$name = 'cetech_de_fee_' . substr( hash( 'sha256', DB_NAME . '|' . $wpdb->prefix ), 0, 12 ) . '_' . $order_id;

		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_SECONDS ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw new Refused( Refused::BUSY );
		}

		try {
			try {
				$order = new WC_Order( $order_id );
				$order->read_meta_data( true );
			} catch ( \Throwable ) {
				throw new Refused( Refused::NOT_FOUND );
			}

			$now = $order->get_id() === $order_id ? FeeArrangementStore::read( $order ) : null;

			if ( null === $now ) {
				throw new Refused( Refused::NOT_FOUND );
			}

			return $step( $order, $now );
		} catch ( Refused $refused ) {
			throw $refused;
		} catch ( \Throwable $error ) {
			$this->logger->error( 'A delivery fee step failed.', [ 'order_id' => $order_id, 'error' => $error->getMessage() ] );
			throw new Refused( Refused::FAILED );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}
