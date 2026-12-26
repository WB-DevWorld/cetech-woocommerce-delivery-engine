<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkQuery;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use WC_Order;
use WP_Post;

/**
 * The ways into Delivery Work from where staff already are: the WordPress dashboard they see after
 * signing in, and a WooCommerce order.
 */
final class DeliveryWorkEntrances {

	public function __construct(
		private readonly DeliveryWorkPage $page,
		private readonly DeliveryWorkQuery $work,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly CodAwaitingShipmentEvaluator $awaiting
	) {
	}

	public function register(): void {
		add_action( 'wp_dashboard_setup', [ $this, 'add_dashboard_box' ] );
		add_action( 'add_meta_boxes', [ $this, 'add_order_box' ], 5, 0 );
		add_action( OverviewPage::DAILY_WORK_ACTION, [ $this, 'render_overview' ] );
	}

	public function render_overview(): void {
		if ( $this->page->is_available() ) {
			AdminPageLayout::open_content_panel( __( 'Delivery Work', 'cetech-woocommerce-delivery-engine' ) );
			$this->render_summary();
			AdminPageLayout::close_content_panel();
		}
	}

	public function add_dashboard_box(): void {
		if ( $this->page->is_available() ) {
			wp_add_dashboard_widget( 'cetech_de_delivery_work', __( 'Delivery Work', 'cetech-woocommerce-delivery-engine' ), [ $this, 'render_summary' ], null, null, 'normal', 'high' );
		}
	}

	/** How much waits at each step, and one button to start. Also on the Delivery Engine overview. */
	public function render_summary(): void {
		$counts = $this->page->counts();
		$mine   = array_sum( array_intersect_key( $counts, array_flip( DeliveryJourney::SHOP_STAGES ) ) );

		echo '<p><strong>' . esc_html(
			0 === $mine
				? __( 'Nothing waits for the shop now.', 'cetech-woocommerce-delivery-engine' )
				/* translators: %d: number of orders */
				: sprintf( _n( '%d order waits for the shop.', '%d orders wait for the shop.', $mine, 'cetech-woocommerce-delivery-engine' ), $mine )
		) . '</strong></p><ul>';

		foreach ( array_filter( $counts ) as $stage => $count ) {
			echo '<li><a href="' . esc_url( DeliveryWorkPage::url( $stage ) ) . '">' . esc_html( DeliveryTaskText::stage( $stage ) ) . '</a>: ' . esc_html( (string) $count ) . '</li>';
		}

		echo '</ul><p><a class="button button-primary" href="' . esc_url( DeliveryWorkPage::url() ) . '">' . esc_html( $mine > 0 ? __( 'Start delivery work', 'cetech-woocommerce-delivery-engine' ) : __( 'Open Delivery Work', 'cetech-woocommerce-delivery-engine' ) ) . '</a></p>';
	}

	public function add_order_box(): void {
		if ( ! $this->page->is_available() ) {
			return;
		}

		add_meta_box( 'cetech_de_order_delivery_work', __( 'Delivery Work', 'cetech-woocommerce-delivery-engine' ), [ $this, 'render_order_box' ], function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order', 'side', 'high' );
	}

	/**
	 * @param WP_Post|WC_Order $post_or_order
	 */
	public function render_order_box( mixed $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : ( $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : null );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$back      = StaffReturn::to( StaffReturn::ORDER, [ 'id' => $order->get_id() ] );
		$shipments = $this->shipments->findByOrderId( $order->get_id() );

		if ( [] === $shipments ) {
			if ( $this->awaiting->should_await_manual_creation( $order ) ) {
				echo '<p>' . esc_html__( 'Nobody has started on this order.', 'cetech-woocommerce-delivery-engine' ) . '</p><p><a class="button button-primary" href="' . esc_url( $back->create_url( $order->get_id() ) ) . '">' . esc_html( DeliveryTaskText::step( DeliveryJourney::CHECK ) ) . '</a></p>';
			} else {
				echo '<p>' . esc_html__( 'There is no delivery work for this order now. It starts by itself when the order is paid.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			}

			return;
		}

		$journeys = $this->work->journeys( $shipments );

		foreach ( $shipments as $shipment ) {
			$journey = $journeys[ $shipment->id ];
			echo '<p><strong>' . esc_html( ShipmentPresentation::staff_reference( $shipment ) ) . '</strong><br />' . esc_html( DeliveryTaskText::position( $journey ) ) . '<br /><span class="description">' . esc_html( DeliveryTaskText::holder( $journey ) ) . '</span></p>';
			echo '<p><a class="button' . ( $journey->is_finished() ? '' : ' button-primary' ) . '" href="' . esc_url( $back->shipment_url( $shipment->id ) ) . '">' . esc_html( DeliveryTaskText::open_button( $journey ) ) . '</a></p>';
		}
	}
}
