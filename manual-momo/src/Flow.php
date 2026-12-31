<?php

declare(strict_types=1);

namespace CetechManualMomo;

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * What happens to the order: placed, details sent, confirmed, rejected, time over. The order's own
 * status is always changed through WooCommerce, so stock, emails and other plugins follow it.
 */
final class Flow {

	private const SWEEP         = 'cetech_momo_sweep';
	private const PICTURE_DAYS  = 90;
	private const WAITING_ORDER = [ 'pending', 'on-hold', 'failed' ];

	public static function hooks(): void {
		add_action( 'admin_init', [ self::class, 'plan_sweep' ] );
		add_action( self::SWEEP, [ self::class, 'sweep' ] );
		add_action( 'woocommerce_order_status_changed', [ self::class, 'follow_order' ], 10, 4 );
		add_action( 'woocommerce_delete_order', [ self::class, 'forget' ] );
		add_action( 'after_delete_post', [ self::class, 'forget' ] );
		add_filter( 'woocommerce_email_enabled_customer_cancelled_order', [ self::class, 'one_email_is_enough' ], 10, 2 );
	}

	public static function plan_sweep(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::SWEEP ) ) {
			as_schedule_recurring_action( time() + 60, 5 * MINUTE_IN_SECONDS, self::SWEEP, [], 'cetech-manual-momo', true );
		}
	}

	public static function stop(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::SWEEP );
		}
	}

	public static function sweep(): void {
		foreach ( Payments::overdue() as $order_id ) {
			self::expire( $order_id );
		}
		Payments::delete_old_pictures( self::PICTURE_DAYS );
	}

	/** The customer pressed "Place order". Throws, with a message for the customer, when MoMo can't be used. */
	public static function place( \WC_Order $order ): void {
		$refusal = self::refusal( $order );
		if ( null !== $refusal ) {
			// WooCommerce already holds the pieces for this order. A customer who then asks for fewer gets a new order,
			// and would be told that too little is left. Trying this order again holds them again.
			wc_release_stock_for_order( $order );
			throw new \Exception( esc_html( $refusal ) );
		}
		$minutes = absint( Gateway::option( 'hold_minutes' ) );
		if ( ! Payments::start( $order->get_id(), $minutes > 0 ? time() + $minutes * MINUTE_IN_SECONDS : 0 ) ) {
			throw new \Exception( esc_html__( 'We could not start this payment. Please try again, or choose another way to pay.', 'cetech-manual-momo' ) );
		}
		$order->update_status( 'on-hold', __( 'Waiting for the customer to send the money by MoMo.', 'cetech-manual-momo' ) );
	}

	private static function refusal( \WC_Order $order ): ?string {
		if ( 'GHS' !== $order->get_currency() ) {
			return __( 'Mobile Money takes Ghana cedi only. Please choose another way to pay.', 'cetech-manual-momo' );
		}
		$most   = absint( Gateway::option( 'max_pieces' ) );
		$pieces = [];
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$product            = $item->get_variation_id() ?: $item->get_product_id();
				$pieces[ $product ] = ( $pieces[ $product ] ?? 0 ) + $item->get_quantity();
			}
		}
		if ( $most > 0 && [] !== $pieces && max( $pieces ) > $most ) {
			/* translators: %d: number of pieces */
			return sprintf( __( 'An order paid by Mobile Money can have at most %d pieces of one product. Lower the number, or choose another way to pay.', 'cetech-manual-momo' ), $most );
		}
		foreach ( Payments::open_orders() as $id ) {
			$other = $id === $order->get_id() ? null : wc_get_order( $id );
			if ( ! $other instanceof \WC_Order || ! $other->has_status( self::WAITING_ORDER ) || self::expire( $id ) ) {
				continue;
			}
			$same_account = $order->get_customer_id() > 0 && $order->get_customer_id() === $other->get_customer_id();
			if ( $same_account || Rules::same_person( $order->get_billing_email(), $order->get_billing_phone(), $other->get_billing_email(), $other->get_billing_phone() ) ) {
				return __( 'You already have a Mobile Money order that is waiting for its payment or for our check. Finish that one first, or cancel it on its page if you have not paid (the link is in the email we sent you). You can also choose another way to pay.', 'cetech-manual-momo' );
			}
		}

		return null;
	}

	/** Ends an order that got no payment details in time. False when its time isn't over. */
	public static function expire( int $order_id ): bool {
		$before = Payments::get( $order_id );
		if ( null === $before || ! Payments::decide( $order_id, [ 'awaiting' ], 'expired', 0 ) ) {
			return false;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return true;
		}
		if ( ! self::cancel( $order, __( 'No MoMo payment details came in time.', 'cetech-manual-momo' ) ) ) {
			Payments::undo( $before, 'expired' );
			return false;
		}
		self::tell_customer( $order, __( 'The time to pay ran out, so this order was cancelled. If you already sent the money, contact us with the transaction ID.', 'cetech-manual-momo' ) );

		return true;
	}

	/**
	 * The customer changed their mind before paying. Only while no details were sent: after that the money
	 * may be on its way, and staff decide. False when the payment doesn't wait any more.
	 */
	public static function cancel_by_customer( \WC_Order $order ): bool {
		$before = Payments::get( $order->get_id() );
		if ( null === $before || ! $order->has_status( self::WAITING_ORDER ) || ! Payments::decide( $order->get_id(), [ 'awaiting' ], 'cancelled', 0 ) ) {
			return false;
		}
		if ( ! self::cancel( $order, __( 'The customer cancelled this order before paying.', 'cetech-manual-momo' ) ) ) {
			Payments::undo( $before, 'cancelled' );
			return false;
		}

		return true;
	}

	/** The staff member saw the money in the wallet. Returns an error message, or null. */
	public static function confirm( \WC_Order $order, string $raw_id, string $seen_total ): ?string {
		$order_id = $order->get_id();
		$payment  = Payments::get( $order_id );
		if ( null === $payment || 'submitted' !== $payment['status'] || ! $order->has_status( self::WAITING_ORDER ) ) {
			return __( 'This payment is not waiting to be checked any more. Nothing was changed.', 'cetech-manual-momo' );
		}
		if ( $seen_total !== (string) $order->get_total() ) {
			return __( 'The total of this order has changed. Compare the new amount with the wallet, then confirm again.', 'cetech-manual-momo' );
		}
		$id = Rules::transaction_id( $raw_id );
		if ( null === $id ) {
			return __( 'That is not a transaction ID. Copy it from the wallet.', 'cetech-manual-momo' );
		}
		if ( self::is_used( $id, $order_id ) || ( $id !== $payment['transaction_id'] && ! Payments::correct_id( $order_id, $id ) ) ) {
			return __( 'Another order already has this transaction ID. Nothing was changed.', 'cetech-manual-momo' );
		}
		$payment = array_merge( $payment, [ 'transaction_id' => $id ] );
		if ( ! Payments::decide( $order_id, [ 'submitted' ], 'confirmed', get_current_user_id() ) ) {
			return __( 'Somebody else has just decided this payment. Nothing was changed.', 'cetech-manual-momo' );
		}
		// payment_complete() reports a failure of another plugin by returning false, sometimes after the order was saved.
		$order->payment_complete( $id );
		$saved = wc_get_order( $order_id );
		if ( ! $saved instanceof \WC_Order || ! $saved->is_paid() ) {
			Payments::undo( $payment, 'confirmed' );
			return __( 'WooCommerce could not mark this order as paid. The payment is still waiting to be checked. Look at the notes of the order.', 'cetech-manual-momo' );
		}
		/* translators: 1: staff member, 2: transaction ID */
		$saved->add_order_note( sprintf( __( 'MoMo payment confirmed by %1$s. Transaction ID %2$s was found in the wallet.', 'cetech-manual-momo' ), wp_get_current_user()->display_name, $id ), 0, true );

		return null;
	}

	/** The money is not there. Returns an error message, or null. */
	public static function reject( \WC_Order $order, string $reason ): ?string {
		$order_id = $order->get_id();
		$payment  = Payments::get( $order_id );
		if ( '' === $reason ) {
			return __( 'Write the reason. The customer reads it.', 'cetech-manual-momo' );
		}
		if ( null === $payment || ! $order->has_status( self::WAITING_ORDER ) || ! Payments::decide( $order_id, [ 'awaiting', 'submitted' ], 'rejected', get_current_user_id(), $reason ) ) {
			return __( 'This payment is not waiting any more. Nothing was changed.', 'cetech-manual-momo' );
		}
		/* translators: 1: staff member, 2: reason */
		if ( ! self::cancel( $order, sprintf( __( 'MoMo payment rejected by %1$s: %2$s', 'cetech-manual-momo' ), wp_get_current_user()->display_name, $reason ) ) ) {
			Payments::undo( $payment, 'rejected' );
			return __( 'WooCommerce could not cancel this order. The payment is still waiting. Look at the notes of the order.', 'cetech-manual-momo' );
		}
		/* translators: %s: reason */
		self::tell_customer( $order, sprintf( __( 'We could not confirm your Mobile Money payment, so this order was cancelled. Reason: %s If money left your wallet, contact us with the transaction ID.', 'cetech-manual-momo' ), rtrim( $reason, '. ' ) . '.' ) );

		return null;
	}

	/** A transaction ID counts once, also when staff typed it into an order by hand. */
	public static function is_used( string $id, int $order_id ): bool {
		if ( Payments::is_claimed( $id, $order_id ) ) {
			return true;
		}
		$orders = wc_get_orders(
			[
				'transaction_id' => $id,
				'limit'          => 5,
				'type'           => 'shop_order',
				'status'         => array_keys( wc_get_order_statuses() ),
			]
		);
		foreach ( (array) $orders as $order ) {
			if ( $order instanceof \WC_Order && $order->get_id() !== $order_id && strtoupper( $order->get_transaction_id() ) === $id ) {
				return true;
			}
		}

		return false;
	}

	/** Staff, or another system, changed the order itself. The list must say the same as the order. */
	public static function follow_order( int $order_id, string $from, string $to, \WC_Order $order ): void {
		$payment = Payments::get( $order_id );
		if ( null === $payment ) {
			return;
		}
		if ( Gateway::ID === $order->get_payment_method() && 'on-hold' === $to && in_array( $payment['status'], [ 'expired', 'rejected', 'cancelled' ], true ) ) {
			$minutes = absint( Gateway::option( 'hold_minutes' ) );
			Payments::start( $order_id, $minutes > 0 ? time() + $minutes * MINUTE_IN_SECONDS : 0 );
			return;
		}
		if ( in_array( $to, wc_get_is_paid_statuses(), true ) ) {
			// Also when the customer paid another way in the end: then this payment just stops waiting.
			$by_momo = Gateway::ID === $order->get_payment_method();
			Payments::decide( $order_id, [ 'awaiting', 'submitted', 'expired', 'rejected', 'cancelled' ], $by_momo ? 'confirmed' : 'cancelled', get_current_user_id(), '', true );
			return;
		}
		if ( in_array( $to, [ 'cancelled', 'refunded', 'failed', 'trash' ], true ) ) {
			Payments::decide( $order_id, [ 'awaiting', 'submitted' ], 'cancelled', get_current_user_id(), '', true );
		}
	}

	/** @param int $id */
	public static function forget( $id ): void {
		// WordPress says this for every deleted post. An order that still exists keeps its payment.
		if ( 'after_delete_post' === current_action() && '' !== (string) OrderUtil::get_order_type( (int) $id ) ) {
			return;
		}
		Payments::delete( (int) $id );
	}

	/** Our own message says why the order was cancelled, so WooCommerce's general one is left out. */
	public static function one_email_is_enough( bool $enabled, mixed $order ): bool {
		if ( ! $enabled || ! $order instanceof \WC_Order || Gateway::ID !== $order->get_payment_method() ) {
			return $enabled;
		}
		$payment = Payments::get( $order->get_id() );

		return null === $payment || ! in_array( $payment['status'], [ 'expired', 'rejected' ], true );
	}

	private static function cancel( \WC_Order $order, string $note ): bool {
		if ( $order->has_status( 'cancelled' ) ) {
			return true;
		}

		return $order->has_status( self::WAITING_ORDER ) && $order->update_status( 'cancelled', $note );
	}

	/** An order note for the customer: WooCommerce sends it by email and shows it in their account. */
	private static function tell_customer( \WC_Order $order, string $text ): void {
		$order->add_order_note( $text, 1 );
	}

	public static function alert_staff( \WC_Order $order ): void {
		$to = array_filter( array_map( 'trim', explode( ',', (string) Gateway::option( 'alert_emails' ) ) ), 'is_email' );
		if ( [] === $to ) {
			return;
		}
		/* translators: %s: order number */
		$subject = sprintf( __( 'MoMo payment to check: order %s', 'cetech-manual-momo' ), $order->get_order_number() );
		$text    = sprintf(
			/* translators: 1: order number, 2: amount */
			__( 'The customer of order %1$s says that %2$s was sent. Look for it in the MoMo wallet, then confirm or reject it.', 'cetech-manual-momo' ),
			esc_html( $order->get_order_number() ),
			esc_html( Rules::cedis( $order->get_total() ) )
		);
		$link = '<p><a href="' . esc_url( StaffPage::url() ) . '">' . esc_html__( 'Open MoMo payments', 'cetech-manual-momo' ) . '</a></p>';
		try {
			$mailer = WC()->mailer();
			$mailer->send( implode( ',', $to ), $subject, $mailer->wrap_message( $subject, '<p>' . $text . '</p>' . $link ) );
		} catch ( \Throwable $problem ) {
			// The payment is saved and waits in the list. A mail fault must not tell the customer that it failed.
			wc_get_logger()->error( 'MoMo alert not sent: ' . $problem->getMessage(), [ 'source' => 'cetech-manual-momo' ] );
		}
	}
}
