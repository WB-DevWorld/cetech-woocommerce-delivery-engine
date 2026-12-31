<?php

declare(strict_types=1);

namespace CetechManualMomo;

/**
 * What the customer sees of a MoMo payment, on "Order received", in their account and in the email:
 * where to send the money, how much time is left, and the form for the details.
 *
 * The order's own key opens it, as on WooCommerce's "Order received" page, so guests can use it too.
 *
 * @phpstan-import-type Payment from Payments
 */
final class CustomerPage {

	private const ENDPOINT = 'cetech_momo';

	public static function hooks(): void {
		add_action( 'woocommerce_thankyou_' . Gateway::ID, [ self::class, 'show' ] );
		add_action( 'woocommerce_view_order', [ self::class, 'show' ], 5 );
		add_action( 'wc_ajax_' . self::ENDPOINT, [ self::class, 'answer' ] );
		add_action( 'woocommerce_email_before_order_table', [ self::class, 'email' ], 10, 3 );
		add_filter( 'woocommerce_thankyou_order_received_text', [ self::class, 'received_text' ], 10, 2 );
		add_filter( 'woocommerce_endpoint_order-received_title', [ self::class, 'page_title' ] );
		add_filter( 'woocommerce_order_email_verification_grace_period', [ self::class, 'grace_period' ], 10, 2 );
	}

	/** @param int $order_id */
	public static function show( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || Gateway::ID !== $order->get_payment_method() || null === self::payment( $order ) ) {
			return;
		}
		wp_enqueue_style( 'cetech-momo', plugins_url( 'assets/customer.css', FILE ), [], VERSION );
		wp_enqueue_script( 'cetech-momo', plugins_url( 'assets/customer.js', FILE ), [], VERSION, [ 'in_footer' => true ] );
		$error = sanitize_key( wp_unslash( $_GET['momo_error'] ?? '' ) );
		echo '<section class="cetech-momo" id="momo" data-momo>' . self::panel( $order, $error ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in panel().
	}

	/** Time that is over ends the order here too, so that the page is right when the site's clock work is late. */
	private static function payment( \WC_Order $order ): ?array {
		Flow::expire( $order->get_id() );

		return Payments::get( $order->get_id() );
	}

	/** Takes the form (with and without JavaScript) and answers the page that asks how the payment stands. */
	public static function answer(): void {
		nocache_headers();
		$order = wc_get_order( absint( $_POST['order'] ?? 0 ) );
		$key   = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) );
		if ( ! $order instanceof \WC_Order || '' === $key || ! $order->key_is_valid( $key ) || Gateway::ID !== $order->get_payment_method() || null === self::payment( $order ) ) {
			wp_send_json( [ 'message' => self::error_text( 'closed' ) ], 404 );
		}
		$step = sanitize_key( $_POST['step'] ?? '' );
		if ( 'cancel' === $step || 'return' === $step ) {
			self::leave( $order, $step );
		}
		$error = match ( $step ) {
			'details' => self::take_details( $order ),
			'extend'  => Payments::extend( $order->get_id() ) ? '' : 'extend',
			default   => '',
		};
		if ( empty( $_POST['json'] ) ) {
			$back = $order->get_checkout_order_received_url();
			wp_safe_redirect( ( '' === $error ? $back : add_query_arg( 'momo_error', $error, $back ) ) . '#momo', 303 );
			exit;
		}
		$order   = wc_get_order( $order->get_id() );
		$payment = Payments::get( $order->get_id() );
		wp_send_json(
			[
				'status'  => $payment['status'],
				'html'    => self::panel( $order, '' ),
				'time'    => 'awaiting' === $payment['status'] ? self::time_left( $order, $payment ) : '',
				'message' => '' === $error ? '' : self::error_text( $error ),
				'field'   => $error,
			]
		);
	}

	/** The customer cancels, or takes the items of an order that ended back into the cart. */
	private static function leave( \WC_Order $order, string $step ): never {
		if ( 'cancel' === $step && ! Flow::cancel_by_customer( $order ) ) {
			wp_safe_redirect( add_query_arg( 'momo_error', 'cancel', $order->get_checkout_order_received_url() ) . '#momo', 303 );
			exit;
		}
		$order = wc_get_order( $order->get_id() );
		$back  = KeptCart::put_back( $order );
		if ( ! $back && 'cancel' === $step ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() . '#momo', 303 );
			exit;
		}
		if ( $back ) {
			/* translators: %s: order number */
			wc_add_notice( sprintf( __( 'Order %s is cancelled. Its items are back in your cart. Do not send money for that order.', 'cetech-manual-momo' ), $order->get_order_number() ), 'notice' );
		}
		wp_safe_redirect( wc_get_cart_url(), 303 );
		exit;
	}

	/** Returns an error code, or '' when the details are saved. */
	private static function take_details( \WC_Order $order ): string {
		$id       = Rules::transaction_id( sanitize_text_field( wp_unslash( $_POST['transaction_id'] ?? '' ) ) );
		$payer    = Rules::momo_number( sanitize_text_field( wp_unslash( $_POST['payer_number'] ?? '' ) ) );
		$whatsapp = Rules::whatsapp_number( sanitize_text_field( wp_unslash( $_POST['whatsapp'] ?? '' ) ) );
		if ( null === $payer ) {
			return 'payer_number';
		}
		if ( null === $id ) {
			return 'transaction_id';
		}
		if ( null === $whatsapp ) {
			return 'whatsapp';
		}
		$payment = Payments::get( $order->get_id() );
		if ( 'awaiting' !== ( $payment['status'] ?? '' ) ) {
			return 'closed';
		}
		$picture = Picture::read( $_FILES['picture'] ?? null );
		if ( is_string( $picture ) ) {
			return $picture;
		}
		if ( null === $picture[0] && self::needs_picture() ) {
			return 'picture_missing';
		}
		if ( Flow::is_used( $id, $order->get_id() ) ) {
			return 'used';
		}
		$result = Payments::submit( $order->get_id(), $id, $payer, $whatsapp, $picture[0], $picture[1] );
		if ( 'ok' !== $result ) {
			return $result;
		}
		$order->add_order_note( __( 'The customer sent MoMo payment details. Check the wallet, then confirm or reject under MoMo payments.', 'cetech-manual-momo' ) );
		Flow::alert_staff( $order );

		return '';
	}

	private static function error_text( string $code ): string {
		return match ( $code ) {
			'payer_number'   => __( 'Enter the MoMo number that sent the money, with 10 digits, for example 024 000 0000.', 'cetech-manual-momo' ),
			'transaction_id' => __( 'Enter the transaction ID from your MoMo message: at least 6 letters and numbers.', 'cetech-manual-momo' ),
			'whatsapp'       => __( 'Enter a WhatsApp number. Start a number from outside Ghana with + and the country code.', 'cetech-manual-momo' ),
			'picture_missing' => __( 'Add a picture of the payment message.', 'cetech-manual-momo' ),
			'picture'        => __( 'We could not read this picture. Use a JPEG, PNG or WebP picture.', 'cetech-manual-momo' ),
			'picture_large'  => __( 'This picture is too large. Use one under 5 MB.', 'cetech-manual-momo' ),
			'used'           => __( 'This transaction ID was already used for another order. Check the ID in your MoMo message.', 'cetech-manual-momo' ),
			'cancel'         => __( 'This order can\'t be cancelled here any more. Contact us if you need help.', 'cetech-manual-momo' ),
			'extend'         => __( 'The time can be extended once, in the last 5 minutes.', 'cetech-manual-momo' ),
			default          => __( 'This order is not waiting for payment details any more. If you already sent the money, contact us with the transaction ID.', 'cetech-manual-momo' ),
		};
	}

	private static function panel( \WC_Order $order, string $error ): string {
		$payment = Payments::get( $order->get_id() );
		if ( 'awaiting' === $payment['status'] ) {
			return '<h2>' . esc_html__( 'Send your payment', 'cetech-manual-momo' ) . '</h2>'
				. '<div data-momo-time>' . self::time_left( $order, $payment ) . '</div>'
				. self::wallet( $order )
				. self::form( $order, $error )
				. self::cancel_form( $order );
		}
		[ $title, $text ] = match ( $payment['status'] ) {
			'submitted' => [ __( 'Payment sent for checking', 'cetech-manual-momo' ), trim( __( 'Thank you. We are looking for your payment in our wallet.', 'cetech-manual-momo' ) . ' ' . self::checked_by( $payment['submitted_at'] ) . ' ' . __( 'You get an email when it is done. You can close this page.', 'cetech-manual-momo' ) ) ],
			'confirmed' => [ __( 'Payment confirmed', 'cetech-manual-momo' ), __( 'We have received your payment.', 'cetech-manual-momo' ) ],
			/* translators: %s: reason */
			'rejected'  => [ __( 'Payment not confirmed', 'cetech-manual-momo' ), sprintf( __( 'We could not confirm this payment, so the order was cancelled. Reason: %s If money left your wallet, contact us with the transaction ID.', 'cetech-manual-momo' ), rtrim( $payment['reason'], '. ' ) . '.' ) ],
			'expired'   => [ __( 'The time to pay ran out', 'cetech-manual-momo' ), __( 'The order was cancelled and its goods went back on sale. Do not send money for it. If you already sent it, contact us with the transaction ID.', 'cetech-manual-momo' ) ],
			default     => [ __( 'This order is not waiting for MoMo any more', 'cetech-manual-momo' ), __( 'Do not send money for it. If you already sent it, contact us with the transaction ID.', 'cetech-manual-momo' ) ],
		};

		return '<div data-momo-poll="' . esc_attr( $payment['status'] ) . '" data-url="' . esc_url( \WC_AJAX::get_endpoint( self::ENDPOINT ) ) . '" data-order="' . esc_attr( (string) $order->get_id() ) . '" data-key="' . esc_attr( $order->get_order_key() ) . '">'
			. '<h2 tabindex="-1">' . esc_html( $title ) . '</h2><p role="status">' . esc_html( $text ) . '</p>'
			. ( 'cancel' === $error ? '<p role="alert" class="cetech-momo-error">' . esc_html( self::error_text( $error ) ) . '</p>' : '' )
			. self::next_step( $order )
			. ( 'submitted' === $payment['status'] ? '<p>' . esc_html__( 'Transaction ID:', 'cetech-manual-momo' ) . ' <strong>' . esc_html( $payment['transaction_id'] ) . '</strong></p>' : '' )
			. '</div>';
	}

	/** @param Payment $payment */
	private static function time_left( \WC_Order $order, array $payment ): string {
		if ( 0 === $payment['expires_at'] ) {
			return '';
		}
		$left = max( 0, $payment['expires_at'] - time() );
		$html = '<p class="cetech-momo-left">'
			/* translators: %s: time of day */
			. esc_html( sprintf( __( 'Pay and send your details before %s. We keep your goods until then.', 'cetech-manual-momo' ), wp_date( (string) get_option( 'time_format' ), $payment['expires_at'] ) ) )
			. ' <strong role="timer" data-momo-left="' . esc_attr( (string) $left ) . '"></strong></p>';
		if ( Rules::can_extend( $payment, time() ) ) {
			$html .= '<form method="post" action="' . esc_url( \WC_AJAX::get_endpoint( self::ENDPOINT ) ) . '">' . self::hidden( $order, 'extend' )
				. '<p>' . esc_html__( 'Need more time? You can add 15 minutes once.', 'cetech-manual-momo' ) . ' <button type="submit" class="button">' . esc_html__( 'Add 15 minutes', 'cetech-manual-momo' ) . '</button></p></form>';
		} elseif ( $payment['extended'] ) {
			$html .= '<p>' . esc_html__( '15 minutes were added. The time can\'t be extended again.', 'cetech-manual-momo' ) . '</p>';
		}

		return $html;
	}

	private static function wallet( \WC_Order $order ): string {
		$number = (string) Gateway::option( 'account_number' );
		$rows   = [
			[ __( 'Amount', 'cetech-manual-momo' ), Rules::cedis( $order->get_total() ), wc_format_decimal( $order->get_total(), 2 ), __( 'Copy the amount', 'cetech-manual-momo' ) ],
			[ __( 'MoMo number', 'cetech-manual-momo' ), (string) preg_replace( '/^(\d{3})(\d{3})/', '$1 $2 ', $number ), $number, __( 'Copy the MoMo number', 'cetech-manual-momo' ) ],
			[ __( 'Account name', 'cetech-manual-momo' ), (string) Gateway::option( 'account_name' ), '', '' ],
			[ __( 'Network', 'cetech-manual-momo' ), (string) Gateway::option( 'network' ), '', '' ],
			[ __( 'Reference', 'cetech-manual-momo' ), $order->get_order_number(), (string) $order->get_order_number(), __( 'Copy the reference', 'cetech-manual-momo' ) ],
		];
		$html   = '<h3>' . esc_html__( '1. Send this from your phone', 'cetech-manual-momo' ) . '</h3><dl>';
		foreach ( $rows as [ $name, $value, $copy, $label ] ) {
			$html .= '<div><dt>' . esc_html( $name ) . '</dt><dd><strong>' . esc_html( html_entity_decode( (string) $value ) ) . '</strong>'
				. ( '' === $copy ? '' : ' <button type="button" class="cetech-momo-copy" hidden data-momo-copy="' . esc_attr( $copy ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html__( 'Copy', 'cetech-manual-momo' ) . '</button>' )
				. '</dd></div>';
		}

		return $html . '</dl><p>' . esc_html__( 'Check that your phone shows this account name before you approve. Send the exact amount in one payment. We never ask for your MoMo PIN or a one-time code.', 'cetech-manual-momo' ) . '</p>'
			. '<p role="status" data-momo-copied data-text="' . esc_attr__( 'Copied.', 'cetech-manual-momo' ) . '"></p>';
	}

	private static function form( \WC_Order $order, string $error ): string {
		$phone = Rules::momo_number( $order->get_billing_phone() ) ?? $order->get_billing_phone();

		return '<form method="post" enctype="multipart/form-data" action="' . esc_url( \WC_AJAX::get_endpoint( self::ENDPOINT ) ) . '" data-momo-form>' . self::hidden( $order, 'details' )
			. '<h3>' . esc_html__( '2. Then tell us you have paid', 'cetech-manual-momo' ) . '</h3>'
			. self::field( 'payer_number', __( 'MoMo number you paid from', 'cetech-manual-momo' ), '', 'type="tel" inputmode="tel" autocomplete="off" maxlength="20" required' )
			. self::field( 'transaction_id', __( 'Transaction ID', 'cetech-manual-momo' ), __( 'It is in the message your network sends after the payment.', 'cetech-manual-momo' ), 'type="text" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="60" required' )
			. self::field( 'whatsapp', __( 'Your WhatsApp number', 'cetech-manual-momo' ), __( 'We write to you here if we can\'t find the payment.', 'cetech-manual-momo' ), 'type="tel" inputmode="tel" maxlength="20" required value="' . esc_attr( $phone ) . '"' )
			. self::field( 'picture', self::needs_picture() ? __( 'Picture of the payment message', 'cetech-manual-momo' ) : __( 'Picture of the payment message (optional)', 'cetech-manual-momo' ), __( 'It helps us find your payment. Only the staff who check payments can see it.', 'cetech-manual-momo' ), 'type="file" accept="image/jpeg,image/png,image/webp"' . ( self::needs_picture() ? ' required' : '' ) )
			. '<p role="alert" class="cetech-momo-error" id="momo-error" data-momo-error tabindex="-1">' . ( '' === $error ? '' : esc_html( self::error_text( $error ) ) ) . '</p>'
			. '<p><button type="submit" class="button alt" data-busy="' . esc_attr__( 'Sending…', 'cetech-manual-momo' ) . '" data-offline="' . esc_attr__( 'We can\'t reach the shop just now. Check your connection and press the button again. What you typed is kept.', 'cetech-manual-momo' ) . '">' . esc_html__( 'I have made payment', 'cetech-manual-momo' ) . '</button></p></form>';
	}

	/** Folded, so that nobody cancels by accident. It opens and works without JavaScript. */
	private static function cancel_form( \WC_Order $order ): string {
		return '<details class="cetech-momo-cancel"><summary>' . esc_html__( 'Cancel this order', 'cetech-manual-momo' ) . '</summary>'
			. '<p>' . esc_html( KeptCart::has( $order ) ? __( 'Your items go back to your cart, where you can change them or choose another way to pay.', 'cetech-manual-momo' ) : __( 'The goods go back on sale.', 'cetech-manual-momo' ) ) . ' '
			. '<strong>' . esc_html__( 'Already sent the money? Do not cancel. Enter the transaction ID above.', 'cetech-manual-momo' ) . '</strong></p>'
			. self::plain_button( $order, 'cancel', __( 'Yes, cancel this order', 'cetech-manual-momo' ) ) . '</details>';
	}

	/** An order that was cancelled must not be a dead end. */
	private static function next_step( \WC_Order $order ): string {
		if ( ! $order->has_status( 'cancelled' ) ) {
			return '';
		}

		return KeptCart::has( $order )
			? self::plain_button( $order, 'return', __( 'Put the items back in my cart', 'cetech-manual-momo' ) )
			: '<p><a class="button" href="' . esc_url( wc_get_page_permalink( 'shop' ) ) . '">' . esc_html__( 'Go to the shop', 'cetech-manual-momo' ) . '</a></p>';
	}

	/** A form that leads to another page, so the script leaves it alone. */
	private static function plain_button( \WC_Order $order, string $step, string $label ): string {
		return '<form method="post" action="' . esc_url( \WC_AJAX::get_endpoint( self::ENDPOINT ) ) . '" data-momo-plain>' . self::hidden( $order, $step )
			. '<p><button type="submit" class="button">' . esc_html( $label ) . '</button></p></form>';
	}

	private static function needs_picture(): bool {
		return 'yes' === Gateway::option( 'picture' );
	}

	/** $attributes is written in this class and already escaped. */
	private static function field( string $name, string $label, string $help, string $attributes ): string {
		return '<p class="form-row form-row-wide"><label for="momo-' . $name . '">' . esc_html( $label ) . '</label>'
			. '<input class="input-text" id="momo-' . $name . '" name="' . $name . '" ' . $attributes . ( '' === $help ? '' : ' aria-describedby="momo-' . $name . '-help"' ) . '>'
			. ( '' === $help ? '' : '<small id="momo-' . $name . '-help">' . esc_html( $help ) . '</small>' ) . '</p>';
	}

	private static function hidden( \WC_Order $order, string $step ): string {
		return '<input type="hidden" name="order" value="' . esc_attr( (string) $order->get_id() ) . '"><input type="hidden" name="key" value="' . esc_attr( $order->get_order_key() ) . '"><input type="hidden" name="step" value="' . esc_attr( $step ) . '">';
	}

	private static function checked_by( int $submitted_at ): string {
		$days = array_map( 'intval', array_values( (array) Gateway::option( 'days' ) ) );
		$when = Rules::checked_by( ( new \DateTimeImmutable( '@' . $submitted_at ) )->setTimezone( wp_timezone() ), (string) Gateway::option( 'opens' ), (string) Gateway::option( 'closes' ), $days );
		if ( null === $when ) {
			return '';
		}
		if ( 'hour' === $when ) {
			return __( 'Please look here again within 1 hour.', 'cetech-manual-momo' );
		}

		/* translators: 1: day and date, 2: time of day */
		return sprintf( __( 'We will have checked it by %1$s, %2$s.', 'cetech-manual-momo' ), wp_date( 'l j F', $when->getTimestamp() ), wp_date( (string) get_option( 'time_format' ), $when->getTimestamp() ) );
	}

	/**
	 * @param \WC_Order $order
	 * @param bool      $sent_to_admin
	 * @param bool      $plain_text
	 */
	public static function email( $order, $sent_to_admin, $plain_text ): void {
		if ( $sent_to_admin || ! $order instanceof \WC_Order || Gateway::ID !== $order->get_payment_method() || ! $order->has_status( 'on-hold' ) ) {
			return;
		}
		$payment = Payments::get( $order->get_id() );
		if ( 'awaiting' !== ( $payment['status'] ?? '' ) ) {
			return;
		}
		/* translators: 1: amount, 2: MoMo number, 3: account name, 4: network, 5: order number */
		$text = sprintf( __( 'Send %1$s by Mobile Money to %2$s (%3$s, %4$s), with the reference %5$s. Then open your order and enter the transaction ID.', 'cetech-manual-momo' ), Rules::cedis( $order->get_total() ), Gateway::option( 'account_number' ), Gateway::option( 'account_name' ), Gateway::option( 'network' ), $order->get_order_number() );
		if ( $payment['expires_at'] > 0 ) {
			/* translators: %s: time of day */
			$text .= ' ' . sprintf( __( 'Do this before %s. After that the order is cancelled.', 'cetech-manual-momo' ), wp_date( (string) get_option( 'time_format' ), $payment['expires_at'] ) );
		}
		$url = $order->get_checkout_order_received_url();
		if ( $plain_text ) {
			echo wp_strip_all_tags( $text ) . "\n\n" . esc_url_raw( $url ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A text email.
			return;
		}
		echo '<p>' . esc_html( $text ) . '</p><p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open your order and enter the transaction ID', 'cetech-manual-momo' ) . '</a></p>';
	}

	/**
	 * @param string          $text
	 * @param \WC_Order|false $order
	 */
	public static function received_text( $text, $order ): string {
		if ( ! $order instanceof \WC_Order || Gateway::ID !== $order->get_payment_method() || 'awaiting' !== ( Payments::get( $order->get_id() )['status'] ?? '' ) ) {
			return (string) $text;
		}

		return __( 'Your order is placed. Pay for it now, with the steps below.', 'cetech-manual-momo' );
	}

	/** "Order received" would sound as if nothing were left to do. */
	public static function page_title( mixed $title ): string {
		$order = wc_get_order( absint( get_query_var( 'order-received' ) ) );
		$waits = $order instanceof \WC_Order && Gateway::ID === $order->get_payment_method() && 'awaiting' === ( Payments::get( $order->get_id() )['status'] ?? '' );

		return $waits ? __( 'Pay for your order', 'cetech-manual-momo' ) : (string) $title;
	}

	/**
	 * WooCommerce asks a guest for their email address when they open "Order received" again after ten
	 * minutes. Phones often load a page again after the customer has used another app, so while the
	 * payment is awaited the question waits too.
	 *
	 * @param int       $seconds
	 * @param \WC_Order $order
	 */
	public static function grace_period( $seconds, $order ): int {
		$payment = $order instanceof \WC_Order && Gateway::ID === $order->get_payment_method() ? Payments::get( $order->get_id() ) : null;
		$created = $order instanceof \WC_Order ? $order->get_date_created() : null;
		if ( null === $payment || null === $created || 'awaiting' !== $payment['status'] ) {
			return (int) $seconds;
		}

		return max( (int) $seconds, $payment['expires_at'] - $created->getTimestamp() );
	}
}
