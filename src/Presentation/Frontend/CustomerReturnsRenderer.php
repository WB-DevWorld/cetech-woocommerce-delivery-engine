<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\Returns\ReturnPolicyHistory;
use CetechDeliveryEngine\Application\Returns\ReturnRequestWords;
use CetechDeliveryEngine\Application\Returns\ReturnWording;
use CetechDeliveryEngine\Application\Shipment\ContactNumber;
use CetechDeliveryEngine\Application\Shipment\ShipmentDispatchDate;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ReturnItem;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;
use WC_Order;

/**
 * Where a customer's returns stand, and the returns policy of the order: on My Account → View Order and
 * on the delivery status page. It shows no amount, name, address, staff note or condition of the goods.
 */
final class CustomerReturnsRenderer {

	private const NO_POLICY_STATUSES = [ 'pending', 'failed', 'cancelled', 'refunded' ];

	public function __construct(
		private readonly ReturnStore $returns,
		private readonly ReturnPolicyHistory $policies,
		private readonly ContactNumber $contact = new ContactNumber(),
		private readonly ?CustomerReturnForm $form = null,
		private readonly ReturnWording $wording = new ReturnWording()
	) {
	}

	public function register(): void {
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_style' ], 10, 0 );
		add_action( 'woocommerce_order_details_after_order_table', [ $this, 'render_on_view_order' ], 17, 1 );
		// The status page checks its visitor itself.
		add_action( DeliveryStatusPage::ORDER_ACTION, [ $this, 'render' ], 10, 1 );
	}

	public function enqueue_style(): void {
		if ( is_view_order_page() ) {
			wp_enqueue_style( CustomerOrderDeliverySummaryRenderer::STYLE_HANDLE, CETECH_DE_URL . 'assets/frontend/customer-order-delivery-summary.css', [], CETECH_DE_VERSION );
		}
	}

	public function render_on_view_order( mixed $order ): void {
		if ( $order instanceof WC_Order && is_view_order_page() && OrderSurfaceAuthority::may_view( $order ) ) {
			$this->render( $order );
		}
	}

	public function render( mixed $order ): void {
		if ( ! $order instanceof WC_Order || $order->get_id() < 1 ) {
			return;
		}
		$returns = $this->returns->for_order( $order->get_id() );
		$policy  = in_array( $order->get_status(), self::NO_POLICY_STATUSES, true ) ? [] : $this->policies->for_order( $order )->sentences();
		if ( [] === $returns && [] === $policy ) {
			return;
		}
		echo '<section class="cetech-de-customer-shipments cetech-de-customer-returns" aria-labelledby="cetech-de-customer-returns-heading">';
		echo '<h2 id="cetech-de-customer-returns-heading">' . esc_html__( 'Returns', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		foreach ( $returns as $return ) {
			$this->render_return( $order, $return );
		}
		foreach ( $policy as $sentence ) {
			echo '<p>' . nl2br( esc_html( $sentence ) ) . '</p>';
		}
		$phone = $this->contact->get();
		if ( true !== $this->form?->render( $order ) && [] !== $policy && '' !== $phone ) {
			/* translators: %s: the store's phone number */
			echo '<p>' . esc_html( sprintf( __( 'To ask for a return, call us on %s.', 'cetech-woocommerce-delivery-engine' ), $phone ) ) . '</p>';
		}
		echo '</section>';
	}

	private function render_return( WC_Order $order, GoodsReturn $return ): void {
		$id = 'cetech-de-customer-return-' . $return->id;
		echo '<article class="cetech-de-customer-shipment" aria-labelledby="' . esc_attr( $id ) . '">';
		/* translators: %s: return number */
		echo '<h3 class="cetech-de-customer-shipment__title" id="' . esc_attr( $id ) . '">' . esc_html( sprintf( __( 'Return %s', 'cetech-woocommerce-delivery-engine' ), $return->reference() ) ) . '</h3>';
		echo '<ul class="cetech-de-customer-shipment__details">';
		echo '<li><span class="label">' . esc_html__( 'Status', 'cetech-woocommerce-delivery-engine' ) . ':</span> <span class="cetech-de-customer-shipment__status">' . esc_html( $this->wording->status( $return ) ) . '</span> <span class="cetech-de-customer-shipment__value">' . esc_html( $this->wording->meaning( $return ) ) . '</span></li>';
		self::row( __( 'Goods', 'cetech-woocommerce-delivery-engine' ), ReturnWording::goods( $return ) );
		if ( null !== $return->received_at ) {
			self::row( __( 'Arrived', 'cetech-woocommerce-delivery-engine' ), ShipmentDispatchDate::to_display( $return->received_at ) );
			$came = array_filter( $return->items, static fn ( ReturnItem $item ): bool => (int) $item->received > 0 );
			if ( array_sum( array_map( static fn ( ReturnItem $item ): int => $item->quantity - (int) $item->received, $return->items ) ) > 0 ) {
				self::row( __( 'What arrived', 'cetech-woocommerce-delivery-engine' ), implode( ', ', array_map( static fn ( ReturnItem $item ): string => $item->name . ' × ' . $item->received, $came ) ) );
			}
		}
		self::row( __( 'Cost of the return', 'cetech-woocommerce-delivery-engine' ), $this->wording->cost( $return ) );
		self::row( __( 'You wrote', 'cetech-woocommerce-delivery-engine' ), ReturnRequestWords::read( $order, $return->id ) );
		echo '</ul>';
		if ( '' !== $return->customer_note ) {
			echo '<p class="cetech-de-customer-shipment__note">' . nl2br( esc_html( $return->customer_note ) ) . '</p>';
		}
		echo '</article>';
	}

	private static function row( string $label, string $value ): void {
		if ( '' !== $value ) {
			echo '<li><span class="label">' . esc_html( $label ) . ':</span> <span class="cetech-de-customer-shipment__value">' . esc_html( $value ) . '</span></li>';
		}
	}
}
