<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationMessage;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationNote;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationSettings;
use WC_Order;
use WP_REST_Request;

/**
 * Lets a customer send the order confirmation to the shop from their own WhatsApp.
 *
 * At checkout there is only a text field. Nobody leaves the shop before paying, and there is no order
 * number yet. The text is added to WooCommerce's own order note, so staff also see it when the customer
 * never opens WhatsApp. The message and the button come on the page after checkout and on the order in
 * the customer's account, until the order is finished.
 */
final class WhatsAppOrderConfirmation {

	public const FIELD           = 'cetech_de_whatsapp_note';
	public const STORE_NAMESPACE = 'cetech-de-whatsapp';
	public const NOTE_LENGTH     = 500;

	private const HANDLE       = 'cetech-de-whatsapp-order-confirmation';
	private const BLOCK_HANDLE = 'cetech-de-whatsapp-checkout-block';

	/** WooCommerce statuses in which the team can still start on the order. */
	private const OPEN_STATUSES = [ 'pending', 'on-hold', 'processing' ];

	/** @var array<int, true> Orders already shown on this page. */
	private array $shown = [];

	/** @param \Closure(): OrderConfirmationMessage $message */
	public function __construct( private readonly OrderConfirmationSettings $settings, private readonly \Closure $message ) {
	}

	public function register(): void {
		// Above the product list, on the page after checkout and in My account. WooCommerce runs it only for people who may see the order.
		add_action( 'woocommerce_order_details_before_order_table', [ $this, 'render_order' ], 1, 1 );
		// For a theme whose order page leaves that place out.
		add_action( 'woocommerce_thankyou', [ $this, 'render_order' ], 30, 1 );

		if ( ! $this->settings->asks_at_checkout() ) {
			return;
		}

		add_action( 'woocommerce_review_order_before_submit', [ $this, 'render_checkout_field' ] );
		add_action( 'woocommerce_checkout_create_order', [ $this, 'save_classic_note' ], 20, 1 );

		if ( did_action( 'woocommerce_blocks_loaded' ) > 0 ) {
			$this->register_store_api_field();
		} else {
			add_action( 'woocommerce_blocks_loaded', [ $this, 'register_store_api_field' ] );
		}
		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_before', [ $this, 'enqueue_block' ] );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'save_block_note' ], 20, 2 );
	}

	/** @param mixed $order The order or its id. */
	public function render_order( mixed $order ): void {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );

		if ( ! $order instanceof WC_Order || isset( $this->shown[ $order->get_id() ] ) || ! $order->has_status( self::OPEN_STATUSES )
			|| FeeArrangementStore::main_order_id( $order ) > 0 || ! OrderSurfaceAuthority::may_view( $order )
		) {
			return;
		}

		$this->shown[ $order->get_id() ] = true;

		$text = ( $this->message )()->text( $order, $this->settings->text( OrderConfirmationSettings::MESSAGE ) );
		$note = self::shorten( (string) $order->get_customer_note() );
		$url  = OrderConfirmationMessage::url( $this->settings->number(), OrderConfirmationMessage::with_note( $text, $note ) );

		$this->enqueue();

		echo '<section class="cetech-de-whatsapp" data-cetech-de-whatsapp data-number="' . esc_attr( $this->settings->number() ) . '" aria-labelledby="cetech-de-whatsapp-title">';
		echo '<h2 id="cetech-de-whatsapp-title">' . esc_html( $this->settings->text( OrderConfirmationSettings::HEADING ) ) . '</h2>';
		echo '<p>' . esc_html( $this->settings->text( OrderConfirmationSettings::INTRO ) ) . '</p>';
		echo '<p class="cetech-de-whatsapp__label" id="cetech-de-whatsapp-message">' . esc_html__( 'Your message', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<div class="cetech-de-whatsapp__message" dir="auto" role="group" aria-labelledby="cetech-de-whatsapp-message" data-message="' . esc_attr( $text ) . '">' . nl2br( esc_html( $text ) ) . '</div>';
		echo '<label class="cetech-de-whatsapp__label" for="cetech-de-whatsapp-note">' . esc_html( self::note_label() ) . '</label>';
		echo '<textarea id="cetech-de-whatsapp-note" dir="auto" rows="3" maxlength="' . esc_attr( (string) self::NOTE_LENGTH ) . '" autocomplete="off">' . esc_textarea( $note ) . '</textarea>';
		echo '<a class="' . esc_attr( self::button_class() ) . '" href="' . esc_url( $url, [ 'https' ] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $this->settings->text( OrderConfirmationSettings::BUTTON ) ) . '</a>';
		echo '<p class="cetech-de-whatsapp__hint">' . esc_html__( 'WhatsApp opens with your message filled in. Press Send there. Your order is already placed, also when you don’t send it.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '</section>';
	}

	public function render_checkout_field(): void {
		$this->enqueue();

		echo '<div class="cetech-de-whatsapp-checkout"><p class="cetech-de-whatsapp-checkout__title">' . esc_html( self::checkout_title() ) . '</p>';
		echo '<p id="cetech-de-whatsapp-checkout-help">' . esc_html( self::checkout_help() ) . '</p>';
		echo '<label for="' . esc_attr( self::FIELD ) . '">' . esc_html( self::note_label() ) . '</label>';
		echo '<textarea id="' . esc_attr( self::FIELD ) . '" name="' . esc_attr( self::FIELD ) . '" rows="2" dir="auto" maxlength="' . esc_attr( (string) self::NOTE_LENGTH ) . '" aria-describedby="cetech-de-whatsapp-checkout-help"></textarea></div>';
	}

	/** WooCommerce has set its own order note and checked the form's nonce by now. */
	public function save_classic_note( mixed $order ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$note = $_POST[ self::FIELD ] ?? '';

		if ( $order instanceof WC_Order && is_string( $note ) ) {
			self::add_note( $order, wp_unslash( $note ) );
		}
	}

	public function register_store_api_field(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			[
				'endpoint'        => 'checkout',
				'namespace'       => self::STORE_NAMESPACE,
				'schema_callback' => static fn (): array => [
					'note' => [
						'description' => 'Text the customer adds for the order confirmation on WhatsApp.',
						'type'        => 'string',
						'context'     => [ 'view', 'edit' ],
						'optional'    => true,
					],
				],
				'schema_type'     => ARRAY_A,
			]
		);
	}

	public function save_block_note( mixed $order, mixed $request ): void {
		if ( ! $order instanceof WC_Order || ! $request instanceof WP_REST_Request ) {
			return;
		}

		$extensions = $request['extensions'];
		$note       = is_array( $extensions ) && is_array( $extensions[ self::STORE_NAMESPACE ] ?? null ) ? ( $extensions[ self::STORE_NAMESPACE ]['note'] ?? '' ) : '';

		if ( is_string( $note ) ) {
			self::add_note( $order, $note );
		}
	}

	public function enqueue_block(): void {
		$this->enqueue_style();
		wp_enqueue_script( self::BLOCK_HANDLE, CETECH_DE_URL . 'assets/frontend/whatsapp-checkout-block.js', [ 'wc-blocks-checkout', 'wp-element' ], CETECH_DE_VERSION, [ 'in_footer' => true ] );
		wp_add_inline_script(
			self::BLOCK_HANDLE,
			'window.cetechDeWhatsAppCheckout = ' . wp_json_encode(
				[
					'namespace' => self::STORE_NAMESPACE,
					'title'     => self::checkout_title(),
					'help'      => self::checkout_help(),
					'label'     => self::note_label(),
					'maxLength' => self::NOTE_LENGTH,
				],
				JSON_HEX_TAG | JSON_HEX_AMP
			) . ';',
			'before'
		);
	}

	/** WooCommerce writes its own note again on every try, so a second try doesn't add the text twice. */
	private static function add_note( WC_Order $order, string $note ): void {
		$note = self::shorten( sanitize_textarea_field( $note ) );

		if ( '' === $note ) {
			$order->delete_meta_data( OrderConfirmationNote::META_KEY );

			return;
		}

		OrderConfirmationNote::add( $order, $note );
	}

	private static function shorten( string $note ): string {
		return trim( mb_substr( trim( $note ), 0, self::NOTE_LENGTH ) );
	}

	private static function checkout_title(): string {
		return __( 'Your message to our fulfilment team', 'cetech-woocommerce-delivery-engine' );
	}

	private static function checkout_help(): string {
		return __( 'After you place your order, you can send us the confirmation on WhatsApp so we can start preparing it sooner.', 'cetech-woocommerce-delivery-engine' );
	}

	private static function note_label(): string {
		return __( 'Anything to add? (optional)', 'cetech-woocommerce-delivery-engine' );
	}

	/** Block themes only style buttons that carry their own class. */
	private static function button_class(): string {
		$theme = function_exists( 'wc_wp_theme_get_element_class_name' ) ? (string) wc_wp_theme_get_element_class_name( 'button' ) : '';

		return trim( 'button alt cetech-de-whatsapp__button ' . $theme );
	}

	private function enqueue(): void {
		$this->enqueue_style();
		wp_enqueue_script( self::HANDLE, CETECH_DE_URL . 'assets/frontend/whatsapp-order-confirmation.js', [], CETECH_DE_VERSION, [ 'in_footer' => true ] );
	}

	private function enqueue_style(): void {
		wp_enqueue_style( self::HANDLE, CETECH_DE_URL . 'assets/frontend/whatsapp-order-confirmation.css', [], CETECH_DE_VERSION );
	}
}
