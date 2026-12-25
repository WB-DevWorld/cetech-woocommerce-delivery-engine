<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend\FeeAfterOrder;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderService;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderSettings;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangementRefused as Refused;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeStatus;
use CetechDeliveryEngine\Presentation\Frontend\OrderSurfaceAuthority;
use WC_Order;

/**
 * On the customer's own order page: the delivery fee staff offered, and the buttons to accept it or
 * collect the goods instead.
 */
final class FeeAnswerPanel {

	public const FIELD = 'cetech_de_fee_answer';

	public const ANCHOR = 'cetech-de-delivery-fee';

	private const ACCEPT  = 'accept';
	private const COLLECT = 'collect';
	private const DECLINE = 'decline';

	/** @param \Closure(): FeeAfterOrderService $service */
	public function __construct( private readonly \Closure $service ) {
	}

	public function register(): void {
		add_action( 'woocommerce_order_details_before_order_table', [ $this, 'render' ], 5, 1 );
		add_action( 'wp_loaded', [ $this, 'handle' ], 20, 0 );
	}

	/** Where the customer can answer. Guests have no account page, so they get the page they saw after ordering. */
	public static function url( WC_Order $order ): string {
		$url = $order->get_customer_id() > 0 ? $order->get_view_order_url() : $order->get_checkout_order_received_url();

		return $url . '#' . self::ANCHOR;
	}

	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked below, once the order is known.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST[ self::FIELD ], $_POST['order_id'], $_POST['order_key'] ) ) {
			return;
		}

		$order_id = absint( wp_unslash( (string) $_POST['order_id'] ) );
		$key      = sanitize_text_field( wp_unslash( (string) $_POST['order_key'] ) );
		$answer   = sanitize_key( wp_unslash( (string) $_POST[ self::FIELD ] ) );
		$offer    = absint( $_POST['offer_number'] ?? 0 );
		$pickup   = absint( $_POST['pickup_location_id'] ?? 0 );
		$nonce    = sanitize_text_field( wp_unslash( (string) ( $_POST['_cetech_de_fee_nonce'] ?? '' ) ) );
		// phpcs:enable
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof WC_Order || ! self::may_answer( $order, $key ) ) {
			wc_add_notice( __( 'We could not find that order. Open it from your email or your account and try again.', 'cetech-woocommerce-delivery-engine' ), 'error' );
			wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
			exit;
		}

		$target = self::url( $order );

		if ( ! wp_verify_nonce( $nonce, self::nonce_action( $order ) ) ) {
			wc_add_notice( __( 'This page was open for a long time. Please choose again.', 'cetech-woocommerce-delivery-engine' ), 'error' );
			wp_safe_redirect( $target );
			exit;
		}

		try {
			switch ( $answer ) {
				case self::ACCEPT:
					$to_pay = ( $this->service )()->accept( $order_id, $offer, FeeArrangement::BY_CUSTOMER );
					$target = null !== $to_pay ? $to_pay->get_checkout_payment_url() : $target;
					break;
				case self::COLLECT:
					( $this->service )()->collect( $order_id, $pickup, FeeArrangement::BY_CUSTOMER );
					break;
				case self::DECLINE:
					( $this->service )()->decline( $order_id, FeeArrangement::BY_CUSTOMER );
					break;
			}
		} catch ( Refused $refused ) {
			wc_add_notice( self::refusal_text( $refused->reason ), 'error' );
		}

		wp_safe_redirect( $target );
		exit;
	}

	/** An order in an account can only be answered by that account. A guest proves the order with its key. */
	private static function may_answer( WC_Order $order, string $key ): bool {
		return '' !== $key && hash_equals( (string) $order->get_order_key(), $key )
			&& ( 0 === $order->get_customer_id() || get_current_user_id() === $order->get_customer_id() );
	}

	private static function nonce_action( WC_Order $order ): string {
		return 'cetech_de_fee_answer_' . $order->get_id();
	}

	public function render( mixed $order ): void {
		if ( ! $order instanceof WC_Order || ! OrderSurfaceAuthority::may_view( $order ) ) {
			return;
		}

		$main_order_id = FeeArrangementStore::main_order_id( $order );

		if ( $main_order_id > 0 ) {
			$main = wc_get_order( $main_order_id );

			if ( $main instanceof WC_Order && $main->get_customer_id() === $order->get_customer_id() ) {
				/* translators: %s: order number */
				echo '<p class="cetech-de-fee-for-order"><a href="' . esc_url( self::url( $main ) ) . '">' . esc_html( sprintf( __( 'This is the delivery fee for order %s. See that order.', 'cetech-woocommerce-delivery-engine' ), $main->get_order_number() ) ) . '</a></p>';
			}

			return;
		}

		$arrangement = null === FeeArrangementStore::read( $order ) ? null : ( $this->service )()->current( $order );

		if ( null === $arrangement || $order->has_status( [ 'cancelled', 'refunded', 'failed' ] ) ) {
			return;
		}

		self::styles();
		echo '<section class="cetech-de-fee" id="' . esc_attr( self::ANCHOR ) . '"><h2>' . esc_html__( 'Your delivery fee', 'cetech-woocommerce-delivery-engine' ) . '</h2>';

		if ( function_exists( 'wc_print_notices' ) && ! is_order_received_page() ) {
			wc_print_notices();
		}

		$this->render_state( $order, $arrangement );
		echo '</section>';
	}

	private function render_state( WC_Order $order, FeeArrangement $arrangement ): void {
		$amount = '<strong class="cetech-de-fee__amount">' . ( $arrangement->is_free() ? esc_html__( 'Free', 'cetech-woocommerce-delivery-engine' ) : wp_kses_post( ShopCurrency::price_html( (float) $arrangement->amount, $order->get_currency() ) ) ) . '</strong>';
		$rule   = FeeAfterOrderSettings::load()->decline_rule;

		switch ( $arrangement->status ) {
			case FeeStatus::WaitingForOffer:
				self::text( __( 'We are working out the delivery fee for your address. We will email it to you, and you can then accept it or collect your order instead. You do not have to do anything now.', 'cetech-woocommerce-delivery-engine' ) );
				$this->form( $order, $arrangement, false );
				break;

			case FeeStatus::Offered:
				echo '<p>' . esc_html__( 'Delivery to your address costs', 'cetech-woocommerce-delivery-engine' ) . ' ' . $amount . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above.
				if ( '' !== $arrangement->note ) {
					echo '<p class="cetech-de-fee__note">' . nl2br( esc_html( $arrangement->note ) ) . '</p>';
				}
				if ( $arrangement->has_ended( time() ) ) {
					self::text( __( 'This fee has ended. Contact us for a new one, or collect your order.', 'cetech-woocommerce-delivery-engine' ) );
				} elseif ( null !== $arrangement->valid_until ) {
					/* translators: %s: date and time */
					self::text( sprintf( __( 'You can accept it until %s.', 'cetech-woocommerce-delivery-engine' ), self::moment( $arrangement->valid_until ) ) );
				}
				$this->form( $order, $arrangement, ! $arrangement->has_ended( time() ) );
				self::text( $rule->customer_text(), 'cetech-de-fee__rule' );
				break;

			case FeeStatus::Accepted:
				$fee_order = wc_get_order( $arrangement->fee_order_id );
				echo '<p>' . esc_html__( 'You accepted the delivery fee of', 'cetech-woocommerce-delivery-engine' ) . ' ' . $amount . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- as above.
				if ( $fee_order instanceof WC_Order && $fee_order->needs_payment() ) {
					self::text( __( 'We send your order as soon as this fee is paid.', 'cetech-woocommerce-delivery-engine' ) );
					echo '<p><a class="' . esc_attr( self::button( 'alt' ) ) . '" href="' . esc_url( $fee_order->get_checkout_payment_url() ) . '">' . esc_html__( 'Pay the delivery fee', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
					$this->form( $order, $arrangement, false );
				} else {
					self::text( __( 'We are waiting for your payment to arrive.', 'cetech-woocommerce-delivery-engine' ) );
				}
				break;

			case FeeStatus::Settled:
				echo '<p>' . esc_html__( 'Delivery fee agreed:', 'cetech-woocommerce-delivery-engine' ) . ' ' . $amount . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- as above.
				if ( FeeArrangementStore::fee_to_collect( $order ) > 0 ) {
					self::text( __( 'You pay it together with your order when it is delivered.', 'cetech-woocommerce-delivery-engine' ) );
				}
				self::text( __( 'We are getting your delivery ready.', 'cetech-woocommerce-delivery-engine' ) );
				break;

			case FeeStatus::Collecting:
				self::text( __( 'You collect this order yourself, so there is no delivery fee. Wait until we tell you that it is ready.', 'cetech-woocommerce-delivery-engine' ) );
				$place = $arrangement->pickup ?? [ 'name' => '', 'address' => '' ];
				self::text( implode( ', ', array_filter( [ $place['name'], $place['address'] ] ) ), 'cetech-de-fee__place' );
				break;

			case FeeStatus::Declined:
				self::text( __( 'You told us that neither the delivery nor collecting suits you. We will contact you.', 'cetech-woocommerce-delivery-engine' ) );
				break;

			case FeeStatus::Closed:
				self::text( __( 'We will contact you about the delivery.', 'cetech-woocommerce-delivery-engine' ) );
				break;
		}
	}

	private function form( WC_Order $order, FeeArrangement $arrangement, bool $can_accept ): void {
		// Staff see the customer's page too, but answer in the admin, under their own name.
		if ( $order->get_customer_id() > 0 && get_current_user_id() !== $order->get_customer_id() ) {
			return;
		}

		$places      = ( $this->service )()->pickup_places();
		$can_decline = FeeStatus::Offered === $arrangement->status && FeeAfterOrderSettings::load()->decline_rule->allows_declining();

		if ( $can_accept ) {
			$this->open_form( $order, $arrangement );
			echo '<button type="submit" class="' . esc_attr( self::button( 'alt' ) ) . '" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( self::ACCEPT ) . '">' . esc_html( $this->accept_label( $order, $arrangement ) ) . '</button></form>';
		}

		if ( [] !== $places ) {
			$this->open_form( $order, $arrangement );
			echo '<fieldset><legend>' . esc_html( $can_accept ? __( 'Or collect your order, without a delivery fee:', 'cetech-woocommerce-delivery-engine' ) : __( 'You can also collect your order, without a delivery fee:', 'cetech-woocommerce-delivery-engine' ) ) . '</legend>';
			foreach ( $places as $place ) {
				$text = implode( ', ', array_filter( [ $place['name'], $place['address'] ] ) );
				if ( 1 === count( $places ) ) {
					echo '<input type="hidden" name="pickup_location_id" value="' . esc_attr( (string) $place['id'] ) . '" /><p>' . esc_html( $text ) . '</p>';
				} else {
					echo '<label class="cetech-de-fee__choice"><input type="radio" name="pickup_location_id" value="' . esc_attr( (string) $place['id'] ) . '" required /> <span>' . esc_html( $text ) . '</span></label>';
				}
			}
			echo '<button type="submit" class="' . esc_attr( self::button() ) . '" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( self::COLLECT ) . '">' . esc_html__( 'I will collect it', 'cetech-woocommerce-delivery-engine' ) . '</button></fieldset></form>';
		}

		if ( $can_decline ) {
			$this->open_form( $order, $arrangement );
			echo '<button type="submit" class="' . esc_attr( self::button( 'cetech-de-fee__neither' ) ) . '" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( self::DECLINE ) . '">' . esc_html__( 'Neither suits me', 'cetech-woocommerce-delivery-engine' ) . '</button></form>';
		}
	}

	private function accept_label( WC_Order $order, FeeArrangement $arrangement ): string {
		return $arrangement->is_free()
			? __( 'Accept the delivery', 'cetech-woocommerce-delivery-engine' )
			/* translators: %s: amount */
			: sprintf( __( 'Accept the delivery fee of %s', 'cetech-woocommerce-delivery-engine' ), FeeAfterOrderService::price( $order, (string) $arrangement->amount ) );
	}

	private function open_form( WC_Order $order, FeeArrangement $arrangement ): void {
		echo '<form method="post" action="' . esc_url( home_url( '/' ) ) . '" class="cetech-de-fee__form">';
		echo '<input type="hidden" name="order_id" value="' . esc_attr( (string) $order->get_id() ) . '" /><input type="hidden" name="order_key" value="' . esc_attr( (string) $order->get_order_key() ) . '" />';
		echo '<input type="hidden" name="offer_number" value="' . esc_attr( (string) $arrangement->offer_number ) . '" />';
		echo '<input type="hidden" name="_cetech_de_fee_nonce" value="' . esc_attr( wp_create_nonce( self::nonce_action( $order ) ) ) . '" />';
	}

	public static function moment( int $timestamp ): string {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/** Block themes only style buttons that carry their own class. */
	private static function button( string $extra = '' ): string {
		$theme = function_exists( 'wc_wp_theme_get_element_class_name' ) ? (string) wc_wp_theme_get_element_class_name( 'button' ) : '';

		return implode( ' ', array_filter( [ 'button', $extra, $theme ] ) );
	}

	private static function text( string $text, string $class = '' ): void {
		if ( '' !== $text ) {
			echo '<p' . ( '' === $class ? '' : ' class="' . esc_attr( $class ) . '"' ) . '>' . esc_html( $text ) . '</p>';
		}
	}

	private static function refusal_text( string $reason ): string {
		return match ( $reason ) {
			Refused::OFFER_CHANGED => __( 'The delivery fee has changed. Please look at the new fee before you answer.', 'cetech-woocommerce-delivery-engine' ),
			Refused::OFFER_ENDED   => __( 'This delivery fee has ended. Contact us for a new one, or collect your order.', 'cetech-woocommerce-delivery-engine' ),
			Refused::WRONG_STEP    => __( 'This order was already answered. Its present state is shown below.', 'cetech-woocommerce-delivery-engine' ),
			Refused::NO_PLACE      => __( 'Choose where you want to collect your order.', 'cetech-woocommerce-delivery-engine' ),
			Refused::ALREADY_PAID  => __( 'Your payment for the delivery is already on its way. Contact us if you want to collect the order instead.', 'cetech-woocommerce-delivery-engine' ),
			Refused::NOT_ALLOWED   => __( 'That is not possible for this order now. Please contact us.', 'cetech-woocommerce-delivery-engine' ),
			default                => __( 'Your answer could not be saved. Nothing has changed. Please try again in a minute.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	private static function styles(): void {
		static $done = false;

		if ( $done ) {
			return;
		}

		$done = true;
		echo '<style>.cetech-de-fee{margin:1.5em 0;padding:1.25em;border:1px solid rgba(0,0,0,.2);border-radius:6px;line-height:1.5;overflow-wrap:anywhere}.cetech-de-fee h2{margin-top:0}.cetech-de-fee__amount{font-size:1.25em;white-space:nowrap}.cetech-de-fee__note{padding-inline-start:.9em;border-inline-start:3px solid rgba(0,0,0,.2)}.cetech-de-fee__form{margin:1em 0}.cetech-de-fee__form fieldset{margin:0;padding:0;border:0;min-width:0}.cetech-de-fee__form legend{padding:0;font-weight:600}.cetech-de-fee__form .button{min-height:44px;max-width:100%;white-space:normal}.cetech-de-fee__choice{display:flex;gap:.6em;align-items:baseline;min-height:44px;padding-block:.5em}</style>';
	}
}
