<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\Order\CustomerOrderDeliverySummaryBuilder;
use CetechDeliveryEngine\Application\Shipment\CustomerShipmentCard;
use CetechDeliveryEngine\Application\Shipment\CustomerShipmentQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use WC_Order;

/**
 * Customer-safe shipment cards on WooCommerce My Account → View Order, and on the delivery status page.
 *
 * Does not render on thank-you, product, cart, checkout, or email surfaces.
 * COR-034: render() shows them only to a viewer OrderSurfaceAuthority accepts for this order.
 * DeliveryStatusPage checks its visitor itself and calls render_cards().
 */
final class CustomerShipmentRenderer {

	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly Requirements $requirements,
		private readonly CustomerShipmentQuery $query
	) {
	}

	public function register(): void {
		if ( ! $this->customer_surface_enabled() ) {
			return;
		}

		if ( ! $this->requirements->is_woocommerce_active() ) {
			return;
		}

		add_action( 'woocommerce_order_details_after_order_table', [ $this, 'render' ], 16, 1 );
	}

	public function render( WC_Order $order ): void {
		if ( ! $this->customer_surface_enabled() ) {
			return;
		}

		if ( ! $this->is_view_order_surface() ) {
			return;
		}

		if ( ! $order instanceof WC_Order || $order->get_id() <= 0 ) {
			return;
		}

		if ( ! OrderSurfaceAuthority::may_view( $order ) ) {
			return;
		}

		$this->render_cards( $this->query->cards_for_order( $order ) );
	}

	/**
	 * @param list<CustomerShipmentCard> $cards
	 */
	public function render_cards( array $cards ): void {
		if ( [] === $cards ) {
			return;
		}

		echo '<section class="cetech-de-customer-shipments" aria-labelledby="cetech-de-customer-shipments-heading">';
		echo '<h2 id="cetech-de-customer-shipments-heading">' . esc_html( $this->section_title( $cards ) ) . '</h2>';

		foreach ( $cards as $card ) {
			$this->render_card( $card );
		}

		echo '</section>';
	}

	/**
	 * @param list<CustomerShipmentCard> $cards
	 */
	private function section_title( array $cards ): string {
		$pickups = count( array_filter( $cards, static fn ( CustomerShipmentCard $card ): bool => $card->is_pickup ) );

		return match ( true ) {
			0 === $pickups => __( 'Delivery shipments', 'cetech-woocommerce-delivery-engine' ),
			count( $cards ) === $pickups => __( 'Store pickup', 'cetech-woocommerce-delivery-engine' ),
			default => __( 'Delivery and store pickup', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	private function render_card( CustomerShipmentCard $card ): void {
		$heading_id = 'cetech-de-customer-shipment-' . sanitize_html_class( $card->reference );

		echo '<article class="cetech-de-customer-shipment" aria-labelledby="' . esc_attr( $heading_id ) . '">';
		echo '<h3 class="cetech-de-customer-shipment__title" id="' . esc_attr( $heading_id ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %s: customer-facing shipment or pickup reference */
				$card->is_pickup ? __( 'Pickup %s', 'cetech-woocommerce-delivery-engine' ) : __( 'Shipment %s', 'cetech-woocommerce-delivery-engine' ),
				$card->reference
			)
		);
		echo '</h3>';

		echo '<ul class="cetech-de-customer-shipment__details">';
		$this->detail_row( $card->is_pickup ? __( 'Pickup location', 'cetech-woocommerce-delivery-engine' ) : __( 'Delivery option', 'cetech-woocommerce-delivery-engine' ), $card->delivery_option_label );
		$this->status_row( $card->status_label, $card->status_help );

		// The order's delivery details already show a pickup's preparation time, next to its address.
		if ( ! $card->is_pickup ) {
			$this->eta_row( $card );
		}

		$this->detail_row( __( 'We’ll keep your items until', 'cetech-woocommerce-delivery-engine' ), $card->keep_until );

		$items = $this->items_text( $card );

		if ( '' !== $items ) {
			$this->detail_row( __( 'Items', 'cetech-woocommerce-delivery-engine' ), $items );
		}

		if ( null !== $card->carrier ) {
			$this->detail_row( __( 'Carrier', 'cetech-woocommerce-delivery-engine' ), $card->carrier );
		}

		if ( null !== $card->tracking_number ) {
			$this->detail_row( __( 'Tracking number', 'cetech-woocommerce-delivery-engine' ), $card->tracking_number );
		}

		if ( null !== $card->dispatch_date_display ) {
			$this->detail_row( __( 'Dispatch date', 'cetech-woocommerce-delivery-engine' ), $card->dispatch_date_display );
		}

		echo '</ul>';

		if ( $this->flags->is_enabled( 'enable_tracking_links' ) && null !== $card->tracking_url ) {
			$accessible = sprintf(
				/* translators: %s: customer-facing shipment reference */
				__( 'Track shipment %s (opens in a new tab)', 'cetech-woocommerce-delivery-engine' ),
				$card->reference
			);

			echo '<p class="cetech-de-customer-shipment__track">';
			echo '<a class="button cetech-de-customer-shipment__track-button" href="' . esc_url( $card->tracking_url ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $accessible ) . '">';
			echo esc_html__( 'Track shipment', 'cetech-woocommerce-delivery-engine' );
			echo '</a>';
			echo '<span class="cetech-de-customer-shipment__track-hint">' . esc_html__( 'Opens in a new tab', 'cetech-woocommerce-delivery-engine' ) . '</span>';
			echo '</p>';
		}

		if ( null !== $card->public_note ) {
			echo '<p class="cetech-de-customer-shipment__note">' . esc_html( $card->public_note ) . '</p>';
		}

		if ( [] !== $card->steps ) {
			echo '<h4 class="cetech-de-customer-shipment__steps-title">' . esc_html__( 'What happened so far', 'cetech-woocommerce-delivery-engine' ) . '</h4>';
			echo '<ol class="cetech-de-customer-shipment__steps">';

			foreach ( $card->steps as $step ) {
				echo '<li><span class="cetech-de-customer-shipment__step">' . esc_html( $step['label'] ) . '</span> <span class="cetech-de-customer-shipment__step-time">' . esc_html( $step['when'] ) . '</span></li>';
			}

			echo '</ol>';
		}

		echo '</article>';
	}

	private function status_row( string $label, string $help = '' ): void {
		if ( '' === $label ) {
			return;
		}

		echo '<li><span class="label">' . esc_html__( 'Status', 'cetech-woocommerce-delivery-engine' ) . ':</span> ';
		echo '<span class="cetech-de-customer-shipment__status">' . esc_html( $label ) . '</span>';

		if ( '' !== $help ) {
			echo ' <span class="cetech-de-customer-shipment__value">' . esc_html( $help ) . '</span>';
		}

		echo '</li>';
	}

	private function eta_row( CustomerShipmentCard $card ): void {
		if ( '' === $card->eta_text ) {
			return;
		}

		$label = $card->to_station ? __( 'Estimated arrival at the station', 'cetech-woocommerce-delivery-engine' ) : __( 'Estimated delivery to your address', 'cetech-woocommerce-delivery-engine' );
		$value = $card->eta_text;

		if ( $card->eta_was_updated ) {
			$value = sprintf(
				/* translators: %s: current estimated delivery text */
				__( '%s (updated estimate)', 'cetech-woocommerce-delivery-engine' ),
				$card->eta_text
			);
		}

		$this->detail_row( $label, $value );
	}

	private function detail_row( string $label, string $value ): void {
		if ( '' === $value ) {
			return;
		}

		echo '<li><span class="label">' . esc_html( $label ) . ':</span> <span class="cetech-de-customer-shipment__value">' . esc_html( $value ) . '</span></li>';
	}

	private function items_text( CustomerShipmentCard $card ): string {
		if ( $card->item_count < 1 ) {
			return '';
		}

		$count_label = sprintf(
			/* translators: %d: number of shipment items */
			_n( '%d item', '%d items', $card->item_count, 'cetech-woocommerce-delivery-engine' ),
			$card->item_count
		);
		$names       = [];
		$shown       = 0;

		foreach ( $card->items as $item ) {
			if ( $shown >= CustomerShipmentQuery::MAX_NAMED_ITEMS ) {
				break;
			}

			$name = $item['name'];

			if ( $item['quantity'] > 1 ) {
				$name .= ' × ' . (string) $item['quantity'];
			}

			$names[] = $name;
			++$shown;
		}

		$remaining = $card->item_count - $shown;

		if ( [] === $names ) {
			return $count_label;
		}

		$text = $count_label . ': ' . implode( ', ', $names );

		if ( $remaining > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %d: number of additional shipment items not listed */
				_n( 'and %d more', 'and %d more', $remaining, 'cetech-woocommerce-delivery-engine' ),
				$remaining
			);
		}

		return $text;
	}

	private function customer_surface_enabled(): bool {
		return $this->flags->is_enabled( 'enable_shipment_records' )
			&& $this->flags->is_enabled( CustomerOrderDeliverySummaryBuilder::SUMMARY_FLAG );
	}

	private function is_view_order_surface(): bool {
		return function_exists( 'is_view_order_page' ) && is_view_order_page();
	}
}
