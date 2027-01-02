<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\Returns\ReturnPolicyHistory;
use CetechDeliveryEngine\Application\Returns\ReturnRefused;
use CetechDeliveryEngine\Application\Returns\ReturnRequests;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use WC_Order;

/**
 * "Request a return" on My Account → View Order, for the customer the order belongs to, and on the
 * delivery status page, whose own check proves the order to a guest.
 */
final class CustomerReturnForm {

	private const FIELD = 'cetech_de_return_request';

	private string $error = '';

	public function __construct(
		private readonly ReturnRequests $requests,
		private readonly ReturnPolicyHistory $policies,
		private readonly DeliveryStatusLinks $links
	) {
	}

	public function register(): void {
		add_action( 'template_redirect', [ $this, 'handle_view_order' ], 5, 0 );
		add_action( DeliveryStatusPage::POST_ACTION, [ $this, 'handle_status_page' ], 10, 1 );
	}

	public function handle_view_order(): void {
		if ( ! isset( $_POST[ self::FIELD ] ) || ! is_view_order_page() ) {
			return;
		}
		$order = wc_get_order( absint( get_query_var( 'view-order' ) ) );
		if ( ! $order instanceof WC_Order || ! self::is_own( $order ) ) {
			return;
		}
		$nonce = $_POST['_wpnonce'] ?? '';
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( sanitize_key( $nonce ), self::FIELD . $order->get_id() ) ) {
			$this->error = __( 'This page was open for too long. Please send your request again.', 'cetech-woocommerce-delivery-engine' );

			return;
		}
		$this->answer( $order, $order->get_view_order_url() );
	}

	/** No nonce: the address of the page holds the order's secret, and who doesn't have it can't send anything. */
	public function handle_status_page( mixed $order ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above.
		if ( $order instanceof WC_Order && isset( $_POST[ self::FIELD ] ) ) {
			$this->answer( $order, $this->links->url_for( $order ) );
		}
	}

	/** False when this customer can ask for nothing now. */
	public function render( WC_Order $order ): bool {
		$own = is_view_order_page();
		if ( $own && ! self::is_own( $order ) ) {
			return false;
		}
		$open = $this->requests->open( $order );
		if ( '' !== $this->error ) {
			echo '<p class="cetech-de-delivery-status__error" role="alert">' . esc_html( $this->error ) . '</p>';
		}
		foreach ( $open as $shipment_id => $lines ) {
			$this->render_form( $order, $shipment_id, $lines, $own ? $order->get_view_order_url() : $this->links->url_for( $order ), $own, count( $open ) > 1 );
		}

		return [] !== $open;
	}

	/** @param array<int, array{name: string, left: int}> $lines */
	private function render_form( WC_Order $order, int $shipment_id, array $lines, string $url, bool $own, bool $several ): void {
		$id    = 'cetech-de-return-request-' . $shipment_id;
		$again = '' !== $this->error && absint( self::posted( self::FIELD ) ) === $shipment_id;
		$title = __( 'Request a return', 'cetech-woocommerce-delivery-engine' );
		echo '<details class="cetech-de-return-request"' . ( $again ? ' open' : '' ) . '><summary>' . esc_html( $several ? $title . ': ' . implode( ', ', array_column( $lines, 'name' ) ) : $title ) . '</summary>';
		echo '<form method="post" action="' . esc_url( $url ) . '#cetech-de-customer-returns-heading">';
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( (string) $shipment_id ) . '" />';
		if ( $own ) {
			wp_nonce_field( self::FIELD . $order->get_id(), '_wpnonce', false );
		}
		echo '<fieldset><legend>' . esc_html__( 'What do you want to return?', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		$typed = $again ? self::quantities() : [];
		foreach ( $lines as $item_id => $line ) {
			$field = $id . '-' . $item_id;
			/* translators: 1: product name, 2: the highest number the customer can enter */
			echo '<p><label for="' . esc_attr( $field ) . '">' . esc_html( sprintf( __( '%1$s (up to %2$d)', 'cetech-woocommerce-delivery-engine' ), $line['name'], $line['left'] ) ) . '</label>';
			echo '<input type="number" inputmode="numeric" min="0" max="' . esc_attr( (string) $line['left'] ) . '" step="1" id="' . esc_attr( $field ) . '" name="cetech_de_return_items[' . esc_attr( (string) $item_id ) . ']" value="' . esc_attr( (string) ( $typed[ $item_id ] ?? ( 1 === count( $lines ) && 1 === $line['left'] ? 1 : 0 ) ) ) . '" /></p>';
		}
		echo '</fieldset>';
		echo '<p><label for="' . esc_attr( $id ) . '-reason">' . esc_html__( 'Why?', 'cetech-woocommerce-delivery-engine' ) . '</label><select id="' . esc_attr( $id ) . '-reason" name="cetech_de_return_reason" required><option value="">' . esc_html__( 'Choose…', 'cetech-woocommerce-delivery-engine' ) . '</option>';
		foreach ( $this->requests->reasons( $order ) as $key => $words ) {
			echo '<option value="' . esc_attr( (string) $key ) . '"' . selected( $again ? self::posted( 'cetech_de_return_reason' ) : '', (string) $key, false ) . '>' . esc_html( $words ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label for="' . esc_attr( $id ) . '-words">' . esc_html__( 'Tell us more (optional)', 'cetech-woocommerce-delivery-engine' ) . '</label><textarea rows="3" maxlength="' . esc_attr( (string) GoodsReturn::NOTE_MAX ) . '" id="' . esc_attr( $id ) . '-words" name="cetech_de_return_words">' . esc_textarea( $again ? self::words() : '' ) . '</textarea></p>';
		$excluded = $this->policies->for_order( $order )->excluded;
		if ( '' !== $excluded ) {
			/* translators: %s: the goods, in the shop's own words */
			echo '<p>' . nl2br( esc_html( sprintf( __( 'We can’t take back: %s', 'cetech-woocommerce-delivery-engine' ), $excluded ) ) ) . '</p>';
		}
		echo '<p>' . esc_html__( 'We look at your request first. Please keep the goods until we answer.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Send my request', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form></details>';
	}

	private function answer( WC_Order $order, string $url ): void {
		ShopperPageCacheGuard::keep_out_of_cache();
		$quantities = array_filter( self::quantities() );
		$reason     = self::posted( 'cetech_de_return_reason' );
		if ( [] === $quantities ) {
			$this->error = __( 'Enter how many you want to return, for at least one product.', 'cetech-woocommerce-delivery-engine' );
		} elseif ( '' === $reason ) {
			$this->error = __( 'Choose why you want to return it.', 'cetech-woocommerce-delivery-engine' );
		} else {
			try {
				$this->requests->ask( $order, absint( self::posted( self::FIELD ) ), $reason, $quantities, self::words() );
			} catch ( ReturnRefused $refused ) {
				$this->error = ReturnRefused::TOO_MANY === $refused->reason
					? __( 'We could not send your request, because it asks to return more than is possible now. Check the numbers, and whether you already asked.', 'cetech-woocommerce-delivery-engine' )
					: __( 'We could not send your request. Look at the returns of this order, or contact us.', 'cetech-woocommerce-delivery-engine' );
			}
		}
		if ( '' === $this->error ) {
			wp_safe_redirect( $url . '#cetech-de-customer-returns-heading', 303 );
			exit;
		}
	}

	private static function is_own( WC_Order $order ): bool {
		return is_user_logged_in() && $order->get_customer_id() === get_current_user_id();
	}

	/** @return array<int, int> */
	private static function quantities(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- checked by the callers; only whole numbers are kept.
		$given = $_POST['cetech_de_return_items'] ?? [];
		$out   = [];
		foreach ( is_array( $given ) ? $given : [] as $id => $value ) {
			if ( is_string( $value ) && 1 === preg_match( '/\A[0-9]{1,6}\z/D', trim( $value ) ) ) {
				$out[ absint( $id ) ] = (int) trim( $value );
			}
		}

		return $out;
	}

	private static function posted( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the callers.
		$value = $_POST[ $name ] ?? '';

		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}

	private static function words(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the callers.
		$value = $_POST['cetech_de_return_words'] ?? '';

		return is_string( $value ) ? sanitize_textarea_field( wp_unslash( $value ) ) : '';
	}
}
