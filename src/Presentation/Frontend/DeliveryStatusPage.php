<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLookup;
use CetechDeliveryEngine\Application\Shipment\ContactNumber;
use CetechDeliveryEngine\Application\Shipment\CustomerShipmentQuery;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppConsent;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppSettings;
use WC_Order;

/**
 * The page where a customer follows a delivery or pickup without signing in: `[cetech_de_delivery_status]`.
 *
 * It shows what staff recorded, item names, tracking and the note to the customer. It never shows a
 * name, address, email address, price or staff note, because a link can be passed on.
 */
final class DeliveryStatusPage {

	/** Fires with the WC_Order below its deliveries. The visitor has been checked by then. */
	public const ORDER_ACTION = 'cetech_de_delivery_status_order';

	/** Fires with the WC_Order when its visitor, who has been checked, sent a form from this page. A handler may redirect. */
	public const POST_ACTION = 'cetech_de_delivery_status_post';

	private const NUMBER_FIELD   = 'cetech_de_status_number';
	private const CONTACT_FIELD  = 'cetech_de_status_contact';
	private const WHATSAPP_FIELD = 'cetech_de_status_whatsapp';

	/** WooCommerce emails to the customer that carry the link, by email id. */
	private const LINKED_EMAILS = [ 'customer_processing_order', 'customer_on_hold_order' ];

	private ?WC_Order $order = null;

	private string $error = '';

	public function __construct(
		private readonly DeliveryStatusLinks $links,
		private readonly DeliveryStatusLookup $lookup,
		private readonly CustomerShipmentQuery $shipments,
		private readonly CustomerShipmentRenderer $cards,
		private readonly WhatsAppSettings $whatsapp,
		private readonly ContactNumber $contact = new ContactNumber()
	) {
	}

	public function register(): void {
		add_action( 'template_redirect', [ $this, 'handle_request' ], 5, 0 );
		add_action( 'woocommerce_thankyou', [ $this, 'render_order_received_link' ], 20, 1 );
		add_action( 'woocommerce_email_after_order_table', [ $this, 'render_email_link' ], 20, 4 );
	}

	/** Runs before anything is printed, so it can redirect and set headers. */
	public function handle_request(): void {
		$page = $this->links->page_id();

		if ( 0 === $page || ! is_page( $page ) ) {
			return;
		}

		wp_enqueue_style(
			CustomerOrderDeliverySummaryRenderer::STYLE_HANDLE,
			CETECH_DE_URL . 'assets/frontend/customer-order-delivery-summary.css',
			[],
			CETECH_DE_VERSION
		);

		// No nonce: the form only reads, and a cached page would hold an expired one.
		// phpcs:disable WordPress.Security.NonceVerification
		$number = self::text( $_POST, self::NUMBER_FIELD );

		if ( isset( $_POST[ self::NUMBER_FIELD ] ) ) {
			ShopperPageCacheGuard::keep_out_of_cache();
			$url = $this->find( $number, self::text( $_POST, self::CONTACT_FIELD ), (string) ( $_SERVER['REMOTE_ADDR'] ?? '0' ) );

			if ( '' !== $url ) {
				$this->go_to( $url );
			}

			return;
		}

		if ( ! isset( $_GET[ DeliveryStatusLinks::ORDER_PARAM ] ) ) {
			return;
		}

		ShopperPageCacheGuard::keep_out_of_cache();
		add_filter( 'wp_robots', 'wp_robots_no_robots' );

		if ( ! headers_sent() ) {
			// The address holds the link's secret, so other sites must not receive it.
			header( 'Referrer-Policy: same-origin' );
		}

		$this->open( absint( $_GET[ DeliveryStatusLinks::ORDER_PARAM ] ), self::text( $_GET, DeliveryStatusLinks::SECRET_PARAM ) );

		if ( null !== $this->order && isset( $_POST[ self::WHATSAPP_FIELD ] ) ) {
			$this->answer_whatsapp( self::text( $_POST, self::WHATSAPP_FIELD ) );
			$this->go_to( $this->links->url_for( $this->order ) );
		}

		if ( null !== $this->order && [] !== $_POST ) {
			do_action( self::POST_ACTION, $this->order );
		}
		// phpcs:enable
	}

	/** The order's own link, or empty with the message to show. */
	public function find( string $number, string $contact, string $client ): string {
		if ( '' === $number || '' === $contact ) {
			$this->error = __( 'Enter your order number and the email address or phone number you used for the order.', 'cetech-woocommerce-delivery-engine' );

			return '';
		}

		if ( ! $this->lookup->may_try( $client, $number ) ) {
			$this->error = __( 'Too many tries. Please wait a minute and try again.', 'cetech-woocommerce-delivery-engine' );

			return '';
		}

		$order = $this->lookup->by_contact( $number, $contact );
		$url   = null === $order ? '' : $this->links->url_for( $order );

		if ( '' === $url ) {
			$this->error = __( 'We couldn’t find a delivery or pickup with those details. Check the order number, and use the email address or phone number you gave with the order.', 'cetech-woocommerce-delivery-engine' );
		}

		return $url;
	}

	public function open( int $order_id, string $secret ): void {
		$this->order = $this->lookup->by_link( $order_id, $secret );

		if ( null === $this->order ) {
			$this->error = __( 'This link no longer works. Enter your order number to look up your delivery.', 'cetech-woocommerce-delivery-engine' );
		}
	}

	/** Stopping always works. Starting needs a working connection and a usable phone number. */
	public function answer_whatsapp( string $answer ): void {
		if ( null === $this->order ) {
			return;
		}

		if ( 'stop' === $answer && WhatsAppConsent::given( $this->order ) ) {
			WhatsAppConsent::record( $this->order, false );
		} elseif ( 'start' === $answer && $this->whatsapp->is_ready() && '' !== WhatsAppConsent::phone( $this->order ) && ! WhatsAppConsent::given( $this->order ) ) {
			WhatsAppConsent::record( $this->order, true );
		}
	}

	/** The shortcode. Prints nothing on any other page than the chosen one, or while the switch is off. */
	public function render(): string {
		$page = $this->links->page_id();

		if ( 0 === $page || ! is_page( $page ) ) {
			return '';
		}

		ob_start();
		echo '<div class="cetech-de-delivery-status">';

		if ( null !== $this->order ) {
			$this->render_order( $this->order );
		} else {
			$this->render_form( (string) get_permalink( $page ) );
		}

		echo '</div>';

		return (string) ob_get_clean();
	}

	private function render_order( WC_Order $order ): void {
		echo '<h2>' . esc_html(
			sprintf(
				/* translators: %s: order number */
				__( 'Order %s', 'cetech-woocommerce-delivery-engine' ),
				$order->get_order_number()
			)
		) . '</h2>';

		$cards   = $this->shipments->cards_for_order( $order, true );
		$message = $this->order_message( $order, [] !== $cards );

		if ( '' !== $message ) {
			echo '<p>' . esc_html( $message ) . '</p>';
		}

		$this->cards->render_cards( $cards );
		do_action( self::ORDER_ACTION, $order );
		$this->render_whatsapp( $order );

		$phone = $this->contact->get();

		if ( '' !== $phone ) {
			echo '<p>' . esc_html__( 'Questions about your delivery?', 'cetech-woocommerce-delivery-engine' ) . ' <a href="' . esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', $phone ), [ 'tel' ] ) . '">' . esc_html(
				sprintf(
					/* translators: %s: the store's phone number */
					__( 'Call us on %s', 'cetech-woocommerce-delivery-engine' ),
					$phone
				)
			) . '</a></p>';
		}
	}

	private function order_message( WC_Order $order, bool $has_shipments ): string {
		return match ( $order->get_status() ) {
			'pending', 'failed' => __( 'This order isn’t paid yet. We’ll start on it when we receive the payment.', 'cetech-woocommerce-delivery-engine' ),
			'on-hold' => __( 'We have your order and are waiting for your payment to be confirmed.', 'cetech-woocommerce-delivery-engine' ),
			'cancelled' => __( 'This order was cancelled.', 'cetech-woocommerce-delivery-engine' ),
			'refunded' => __( 'This order was refunded.', 'cetech-woocommerce-delivery-engine' ),
			default => $has_shipments ? '' : __( 'We have your order. Each step will show here once we start on it.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	private function render_whatsapp( WC_Order $order ): void {
		$given = WhatsAppConsent::given( $order );
		$phone = WhatsAppConsent::phone( $order );

		if ( ! $given && ( ! $this->whatsapp->is_ready() || '' === $phone || in_array( $order->get_status(), [ 'completed', 'cancelled', 'refunded' ], true ) ) ) {
			return;
		}

		$end = substr( $phone, -3 );

		echo '<form class="cetech-de-delivery-status__whatsapp" method="post" action="' . esc_url( $this->links->url_for( $order ) ) . '"><p>';

		// Changing this text? Raise WhatsAppConsent::WORDING.
		echo esc_html(
			sprintf(
				$given
					/* translators: %s: last three digits of the customer's phone number */
					? __( 'You get WhatsApp messages about this order on the number ending in %s.', 'cetech-woocommerce-delivery-engine' )
					/* translators: %s: last three digits of the customer's phone number */
					: __( 'Do you want WhatsApp messages about this order, on the number ending in %s? We send one when its delivery status changes, and nothing else. WhatsApp receives your phone number, order number and the link to this page. You can stop at any time.', 'cetech-woocommerce-delivery-engine' ),
				$end
			)
		);
		echo '</p><button type="submit" class="button" name="' . esc_attr( self::WHATSAPP_FIELD ) . '" value="' . ( $given ? 'stop' : 'start' ) . '">';
		echo esc_html( $given ? __( 'Stop WhatsApp messages', 'cetech-woocommerce-delivery-engine' ) : __( 'Yes, message me on WhatsApp', 'cetech-woocommerce-delivery-engine' ) );
		echo '</button></form>';
	}

	private function render_form( string $action ): void {
		if ( '' !== $this->error ) {
			echo '<p class="cetech-de-delivery-status__error" role="alert" id="cetech-de-status-error">' . esc_html( $this->error ) . '</p>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- shown again to the person who typed it.
		$number = self::text( $_POST, self::NUMBER_FIELD );

		echo '<form class="cetech-de-delivery-status__form" method="post" action="' . esc_url( $action ) . '">';
		echo '<p><label for="cetech-de-status-number">' . esc_html__( 'Order number', 'cetech-woocommerce-delivery-engine' ) . '</label>';
		echo '<input type="text" id="cetech-de-status-number" name="' . esc_attr( self::NUMBER_FIELD ) . '" value="' . esc_attr( $number ) . '" maxlength="40" required autocomplete="off" aria-describedby="cetech-de-status-number-help" />';
		echo '<span id="cetech-de-status-number-help">' . esc_html__( 'It is in your order confirmation email.', 'cetech-woocommerce-delivery-engine' ) . '</span></p>';
		echo '<p><label for="cetech-de-status-contact">' . esc_html__( 'Email address or phone number on the order', 'cetech-woocommerce-delivery-engine' ) . '</label>';
		echo '<input type="text" id="cetech-de-status-contact" name="' . esc_attr( self::CONTACT_FIELD ) . '" maxlength="200" required /></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Show my delivery', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';
		echo '</form>';
	}

	/** On the page after checkout, only for the person who placed the order. */
	public function render_order_received_link( mixed $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || 'failed' === $order->get_status() || ! OrderSurfaceAuthority::may_view( $order ) ) {
			return;
		}

		$url = $this->links->url_for( $order );

		if ( '' !== $url ) {
			echo '<p class="cetech-de-delivery-status-link"><a href="' . esc_url( $url ) . '">' . esc_html__( 'Follow your delivery or pickup', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
		}
	}

	public function render_email_link( mixed $order, mixed $to_staff = false, mixed $plain = false, mixed $email = null ): void {
		if ( ! $order instanceof WC_Order || $to_staff || ! is_object( $email ) || ! in_array( $email->id ?? '', self::LINKED_EMAILS, true ) ) {
			return;
		}

		$url = $this->links->url_for( $order );

		if ( '' === $url ) {
			return;
		}

		$label = __( 'Follow your delivery or pickup', 'cetech-woocommerce-delivery-engine' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a plain text email.
		echo $plain ? "\n" . $label . ': ' . esc_url_raw( $url ) . "\n" : '<p><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
	}

	private function go_to( string $url ): never {
		wp_safe_redirect( $url, 303 );
		exit;
	}

	/** @param array<string, mixed> $source */
	private static function text( array $source, string $name ): string {
		$value = $source[ $name ] ?? '';

		return is_string( $value ) ? substr( trim( sanitize_text_field( wp_unslash( $value ) ) ), 0, 200 ) : '';
	}
}
