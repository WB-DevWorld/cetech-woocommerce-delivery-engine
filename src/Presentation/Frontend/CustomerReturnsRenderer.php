<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\Returns\ReturnChoices;
use CetechDeliveryEngine\Application\Returns\ReturnPolicyHistory;
use CetechDeliveryEngine\Application\Shipment\ContactNumber;
use CetechDeliveryEngine\Application\Shipment\ShipmentDispatchDate;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ReturnItem;
use CetechDeliveryEngine\Domain\Returns\ReturnMethod;
use CetechDeliveryEngine\Domain\Returns\ReturnOutcome;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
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
		private readonly ReturnChoices $choices = new ReturnChoices()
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
			$this->render_return( $return );
		}
		foreach ( $policy as $sentence ) {
			echo '<p>' . nl2br( esc_html( $sentence ) ) . '</p>';
		}
		$phone = $this->contact->get();
		if ( [] !== $policy && '' !== $phone ) {
			/* translators: %s: the store's phone number */
			echo '<p>' . esc_html( sprintf( __( 'To ask for a return, call us on %s.', 'cetech-woocommerce-delivery-engine' ), $phone ) ) . '</p>';
		}
		echo '</section>';
	}

	private function render_return( GoodsReturn $return ): void {
		$id = 'cetech-de-customer-return-' . $return->id;
		echo '<article class="cetech-de-customer-shipment" aria-labelledby="' . esc_attr( $id ) . '">';
		/* translators: %s: return number */
		echo '<h3 class="cetech-de-customer-shipment__title" id="' . esc_attr( $id ) . '">' . esc_html( sprintf( __( 'Return %s', 'cetech-woocommerce-delivery-engine' ), $return->reference() ) ) . '</h3>';
		echo '<ul class="cetech-de-customer-shipment__details">';
		echo '<li><span class="label">' . esc_html__( 'Status', 'cetech-woocommerce-delivery-engine' ) . ':</span> <span class="cetech-de-customer-shipment__status">' . esc_html( $return->status->label() ) . '</span> <span class="cetech-de-customer-shipment__value">' . esc_html( $this->meaning( $return ) ) . '</span></li>';
		self::row( __( 'Goods', 'cetech-woocommerce-delivery-engine' ), implode( ', ', array_map( static fn ( ReturnItem $item ): string => $item->name . ' × ' . $item->quantity, $return->items ) ) );
		if ( null !== $return->received_at ) {
			self::row( __( 'Arrived', 'cetech-woocommerce-delivery-engine' ), ShipmentDispatchDate::to_display( $return->received_at ) );
			$came = array_filter( $return->items, static fn ( ReturnItem $item ): bool => (int) $item->received > 0 );
			if ( array_sum( array_map( static fn ( ReturnItem $item ): int => $item->quantity - (int) $item->received, $return->items ) ) > 0 ) {
				self::row( __( 'What arrived', 'cetech-woocommerce-delivery-engine' ), implode( ', ', array_map( static fn ( ReturnItem $item ): string => $item->name . ' × ' . $item->received, $came ) ) );
			}
		}
		self::row(
			__( 'Cost of the return', 'cetech-woocommerce-delivery-engine' ),
			match ( true ) {
				$return->reason->is_undelivered(), ReturnStatus::Cancelled === $return->status => '',
				ReturnPayer::Shop === $return->payer => __( 'We pay for it.', 'cetech-woocommerce-delivery-engine' ),
				ReturnPayer::Customer === $return->payer => __( 'You pay for it.', 'cetech-woocommerce-delivery-engine' ),
				default => '',
			}
		);
		echo '</ul>';
		if ( '' !== $return->customer_note ) {
			echo '<p class="cetech-de-customer-shipment__note">' . nl2br( esc_html( $return->customer_note ) ) . '</p>';
		}
		echo '</article>';
	}

	/** What the status means for the customer now. It never promises a later step. */
	private function meaning( GoodsReturn $return ): string {
		return match ( $return->status ) {
			ReturnStatus::Expected => '' !== $this->choices->customer_sentence( $return ) ? $this->choices->customer_sentence( $return ) : match ( $return->method ) {
				ReturnMethod::CustomerBrings => __( 'Please bring the goods to our shop.', 'cetech-woocommerce-delivery-engine' ),
				ReturnMethod::ShopCollects   => __( 'We will collect the goods from you.', 'cetech-woocommerce-delivery-engine' ),
				ReturnMethod::CustomerSends  => __( 'Please send the goods to us.', 'cetech-woocommerce-delivery-engine' ),
				ReturnMethod::Undelivered    => __( 'The goods are coming back to our shop.', 'cetech-woocommerce-delivery-engine' ),
			},
			ReturnStatus::OnTheWay  => __( 'The goods are on their way back to our shop.', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::Received  => __( 'We have the goods and are checking them.', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::Cancelled => '',
			ReturnStatus::Completed => match ( $return->outcome ) {
				ReturnOutcome::Refunded  => __( 'We made a refund for this return. How soon you see the money depends on how you paid.', 'cetech-woocommerce-delivery-engine' ),
				ReturnOutcome::Replaced  => __( 'We replaced the goods.', 'cetech-woocommerce-delivery-engine' ),
				ReturnOutcome::Repaired  => __( 'We repaired the goods.', 'cetech-woocommerce-delivery-engine' ),
				ReturnOutcome::SentAgain => __( 'We delivered the goods again.', 'cetech-woocommerce-delivery-engine' ),
				ReturnOutcome::GivenBack => __( 'We gave the goods back to you.', 'cetech-woocommerce-delivery-engine' ),
				default                  => __( 'Contact us if you have a question about it.', 'cetech-woocommerce-delivery-engine' ),
			},
		};
	}

	private static function row( string $label, string $value ): void {
		if ( '' !== $value ) {
			echo '<li><span class="label">' . esc_html( $label ) . ':</span> <span class="cetech-de-customer-shipment__value">' . esc_html( $value ) . '</span></li>';
		}
	}
}
