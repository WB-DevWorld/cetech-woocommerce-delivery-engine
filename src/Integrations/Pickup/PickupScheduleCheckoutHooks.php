<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Pickup;

use CetechDeliveryEngine\Application\Checkout\CheckoutRefusalAlerts;
use CetechDeliveryEngine\Application\Order\OrderDeliveryLineSnapshot;
use CetechDeliveryEngine\Application\Order\PromiseOrderFreeze;
use CetechDeliveryEngine\Application\Pickup\OrderCollectionDays;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleService;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleTexts;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Pickup\PickupRefusal;
use CetechDeliveryEngine\Support\Logger;

/**
 * Ties collection days to the life of a WooCommerce order.
 *
 * - Placing (Classic and Blocks) and the pay-for-order page hold the days before payment starts. An
 *   order that cannot hold them is refused there, so nobody pays for a place they did not get.
 * - An unpaid order holds its days as long as WooCommerce holds stock for it (one hour if the shop
 *   holds stock without a limit). Paying or accepting the order keeps them.
 * - A customer's next order takes the place of their own unpaid order when it needs it.
 * - Cancelling, refunding, failing, trashing or deleting the order gives them back.
 */
final class PickupScheduleCheckoutHooks {

	private const DEFAULT_HOLD_MINUTES = 60;

	private const GIVES_BACK = [ 'cancelled', 'refunded', 'failed' ];

	/** An order in one of these is neither paid nor accepted. */
	public const NOT_ACCEPTED_YET = [ 'pending', 'checkout-draft', 'auto-draft', 'draft' ];

	public function __construct(
		private readonly PickupScheduleService $schedules,
		private readonly PickupScheduleTexts $texts,
		private readonly Logger $logger,
		private readonly ?\Closure $remember_order = null
	) {
	}

	/** Only while the switch is on. After the line snapshots (10) and the promise freeze (20), before the emergency check. */
	public function register_checkout(): void {
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'place_classic' ], 30, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'place_store_api' ], 30, 1 );
		add_action( 'woocommerce_before_pay_action', [ $this, 'before_pay' ], 30, 1 );
	}

	/** Always, so an order placed while the switch was on still keeps or returns its days after it is turned off. */
	public function register_order_life(): void {
		add_action( 'woocommerce_order_status_changed', [ $this, 'status_changed' ], 10, 4 );
		add_action( 'woocommerce_trash_order', [ $this, 'order_removed' ], 10, 1 );
		add_action( 'woocommerce_before_delete_order', [ $this, 'order_removed' ], 10, 1 );
		add_action( 'woocommerce_untrash_order', [ $this, 'order_restored' ], 10, 1 );
	}

	public function place_classic( mixed $order_id, mixed $posted = null, mixed $order = null ): void {
		unset( $posted );
		$order   = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		$message = $order instanceof \WC_Order ? $this->secure( $order, $this->texts->shown_days() ) : null;
		if ( null !== $message ) {
			// The page behind the message still shows the earlier day; this makes WooCommerce redraw it.
			WC()?->session?->set( 'refresh_totals', true );
			// WooCommerce catches this, shows it as the checkout error and does not start payment.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce escapes its notices.
			throw new \Exception( $message );
		}
	}

	public function place_store_api( mixed $order ): void {
		$message = $order instanceof \WC_Order ? $this->secure( $order, $this->texts->shown_days() ) : null;
		if ( null === $message ) {
			return;
		}
		$class = '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';
		if ( class_exists( $class ) ) {
			throw new $class( 'cetech_de_pickup_day', $message, 409 );
		}
		throw new \RuntimeException( $message );
	}

	/** This hook runs outside WooCommerce's own error handling, so a refusal goes back to the pay page. */
	public function before_pay( mixed $order ): void {
		if ( ! $order instanceof \WC_Order || ! $order->needs_payment() ) {
			return;
		}
		$before  = OrderCollectionDays::read( $order, true );
		$message = $this->secure( $order, [] );
		if ( null === $message ) {
			foreach ( OrderCollectionDays::read( $order ) as $id => $day ) {
				if ( isset( $before[ $id ] ) && $before[ $id ]->date !== $day->date ) {
					$message = sprintf(
						/* translators: %s: a day and opening hours, such as "Tue 2 Dec, 09:00–17:00". */
						__( 'Your collection day has changed to %s, because the earlier day was no longer held. You have not been charged. If that day suits you, pay again.', 'cetech-woocommerce-delivery-engine' ),
						PickupScheduleTexts::day( $day )
					);
				}
			}
		}
		if ( null !== $message ) {
			wc_add_notice( $message, 'error' );
			wp_safe_redirect( $order->get_checkout_payment_url(), 303 );
			$this->end_request();
		}
	}

	public function status_changed( mixed $order_id, mixed $from = '', mixed $to = '', mixed $order = null ): void {
		unset( $from );
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! OrderCollectionDays::has( $order ) || in_array( $to, self::NOT_ACCEPTED_YET, true ) ) {
			return;
		}

		try {
			if ( in_array( $to, self::GIVES_BACK, true ) ) {
				$this->give_back( $order );
			} else {
				$this->keep( $order );
			}
		} catch ( \Throwable $error ) {
			// The order itself has already changed; staff can still see its planned day.
			$this->logger->error( 'Collection days could not be updated for an order.', [ 'order_id' => $order->get_id(), 'status' => (string) $to, 'error' => $error->getMessage() ] );
		}
	}

	/** The order record is on its way out, so only the days are given back; nothing is written on it. */
	public function order_removed( mixed $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! OrderCollectionDays::has( $order ) ) {
			return;
		}
		try {
			$this->schedules->release( $order->get_id() );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Collection days could not be given back for a removed order.', [ 'order_id' => $order->get_id(), 'error' => $error->getMessage() ] );
		}
	}

	public function order_restored( mixed $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->status_changed( $order->get_id(), 'trash', $order->get_status(), $order );
		}
	}

	/** @return string|null What to tell the customer when the order may not go on. */
	private function secure( \WC_Order $order, array $shown ): ?string {
		$names = [];
		foreach ( PromiseOrderFreeze::saved_line_snapshots( $order ) as $line ) {
			if ( $line instanceof OrderDeliveryLineSnapshot && FulfilmentChoice::StorePickup->value === $line->fulfilment_choice && ( $line->pickup_location_id ?? 0 ) > 0 ) {
				$names[ $line->pickup_location_id ] = PickupScheduleSurfaces::name( (string) $line->pickup_location_label );
			}
		}
		if ( [] === $names && ! OrderCollectionDays::has( $order ) ) {
			return null;
		}

		$gave_way = [];
		try {
			$days = $this->schedules->secure( $order->get_id(), array_keys( $names ), array_intersect_key( $shown, $names ), $this->hold_ends(), $gave_way );
		} catch ( PickupRefusal $refusal ) {
			return $this->texts->refusal( $refusal, $names[ $refusal->location_id ] );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'A collection day could not be held.', [ 'order_id' => $order->get_id(), 'error' => $error->getMessage() ] );
			( new CheckoutRefusalAlerts() )->record( CheckoutRefusalAlerts::PICKUP_DAY_FAILED );

			return __( 'We could not confirm your collection day. Your order has not been placed. Please try again.', 'cetech-woocommerce-delivery-engine' );
		}

		if ( [] !== $days || OrderCollectionDays::has( $order ) ) {
			OrderCollectionDays::write( $order, $days );
		}
		if ( [] !== $days && null !== $this->remember_order ) {
			( $this->remember_order )( $order->get_id() );
		}
		foreach ( $gave_way as $earlier_id ) {
			$this->tell_earlier_order( $earlier_id, $order );
		}

		return null;
	}

	/** The new order is safe already, so a failure here is only logged. */
	private function tell_earlier_order( int $earlier_id, \WC_Order $order ): void {
		try {
			$earlier = wc_get_order( $earlier_id );
			// Paid in this very moment? Then it has a place again and keeps showing it.
			if ( ! $earlier instanceof \WC_Order || $this->schedules->holds( $earlier_id ) ) {
				return;
			}
			OrderCollectionDays::write( $earlier, OrderCollectionDays::read( $earlier, true ), false );
			/* translators: %s: order number */
			$earlier->add_order_note( sprintf( __( 'The customer placed a new order, %s, before paying this one. The new order took over the collection place. If this order is still paid, it gets a place again when there is room.', 'cetech-woocommerce-delivery-engine' ), $order->get_order_number() ) );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'An unpaid order could not be told that its collection place went to a newer order.', [ 'order_id' => $earlier_id, 'error' => $error->getMessage() ] );
		}
	}

	private function keep( \WC_Order $order ): void {
		$changes = $this->schedules->confirm( $order->get_id() );
		if ( [] === $changes ) {
			return;
		}
		OrderCollectionDays::write( $order, array_map( static fn ( array $change ) => $change['day'], $changes ) + OrderCollectionDays::read( $order, true ) );
		foreach ( $changes as $change ) {
			if ( $change['over'] ) {
				/* translators: %s: a day and opening hours. */
				$order->add_order_note( sprintf( __( 'This order was accepted after its collection place had been given back, and no later day has room. It is still planned for %s, which is over the daily limit or closed. Please agree a day with the customer.', 'cetech-woocommerce-delivery-engine' ), PickupScheduleTexts::day( $change['day'] ) ) );
			} elseif ( $change['moved'] ) {
				/* translators: %s: a day and opening hours. */
				$order->add_order_note( sprintf( __( 'This order was accepted after its collection place had been given back. The planned collection day is now %s. Please tell the customer.', 'cetech-woocommerce-delivery-engine' ), PickupScheduleTexts::day( $change['day'] ) ) );
			}
		}
	}

	private function give_back( \WC_Order $order ): void {
		$this->schedules->release( $order->get_id() );
		OrderCollectionDays::write( $order, OrderCollectionDays::read( $order, true ), false );
	}

	private function hold_ends(): \DateTimeImmutable {
		$minutes = (int) get_option( 'woocommerce_hold_stock_minutes', self::DEFAULT_HOLD_MINUTES );

		return new \DateTimeImmutable( '+' . ( $minutes > 0 ? $minutes : self::DEFAULT_HOLD_MINUTES ) . ' minutes', new \DateTimeZone( 'UTC' ) );
	}

	private function end_request(): never {
		exit;
	}
}
