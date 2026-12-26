<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentQuery;
use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkQuery;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkRow;
use CetechDeliveryEngine\Application\Shipment\OrderFinder;
use CetechDeliveryEngine\Application\Shipment\ShipmentCreationIssueQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;

/**
 * The first page of the day for delivery staff: every order that still needs something, what it
 * needs, and one button that opens exactly that task.
 *
 * Shows customers' names, so it needs the same permission as Shipments. It only reads.
 */
final class DeliveryWorkPage {

	public const SLUG = 'cetech-delivery-engine-work';

	/** Lets a module add its own waiting work above the list, for example returns that arrived. */
	public const NOTICES_ACTION = 'cetech_de_delivery_work_notices';

	/** Names of the riders who have these shipments: ( array<int, string> $names, list<int> $shipment_ids ). */
	public const RIDERS_FILTER = 'cetech_de_shipment_rider_names';

	private const LISTED_ITEMS = 3;

	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly DeliveryWorkQuery $query,
		private readonly CodAwaitingShipmentQuery $awaiting,
		private readonly ShipmentCreationIssueQuery $creation_issues,
		private readonly AdminActionHandler $actions
	) {
	}

	public static function url( string $stage = '' ): string {
		return StaffReturn::to( StaffReturn::WORK, [ 'stage' => $stage ] )->url();
	}

	public function is_available(): bool {
		return $this->flags->is_enabled( 'enable_shipment_records' ) && current_user_can( 'manage_shipments' ) && ! AdminPageAccess::current_user_is_restricted();
	}

	/**
	 * Open work per list. Cash on delivery orders without a record count as new.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		$counts                                = $this->query->counts();
		$counts[ DeliveryJourney::STAGE_NEW ] += $this->awaiting->count();

		return $counts;
	}

	public function render(): void {
		AdminPageAccess::require_capability( 'manage_shipments' );

		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'cetech-woocommerce-delivery-engine' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view choice.
		$stage  = isset( $_GET['stage'] ) && is_string( $_GET['stage'] ) ? sanitize_key( wp_unslash( $_GET['stage'] ) ) : '';
		$stage  = in_array( $stage, DeliveryJourney::OPEN_STAGES, true ) ? $stage : '';
		$typed  = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( (string) $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$search = OrderFinder::clean( $typed );
		$orders = [];
		$open   = $this->query->counts();
		$counts = [ DeliveryJourney::STAGE_NEW => $open[ DeliveryJourney::STAGE_NEW ] + $this->awaiting->count() ] + $open;
		$stages = '' === $stage ? DeliveryJourney::OPEN_STAGES : [ $stage ];

		if ( '' !== $search ) {
			[ 'rows' => $rows, 'total' => $total, 'order_ids' => $found ] = $this->query->search( $search, $page );

			$stage  = '';
			$orders = 1 !== $page ? [] : $this->awaiting->list( 50, static fn ( int $id ): bool => in_array( $id, $found, true ) || ( ctype_digit( $search ) && str_starts_with( (string) $id, $search ) ) );
		} else {
			$total = array_sum( array_intersect_key( $open, array_flip( $stages ) ) );
			// Finished work leaves the list, so a page that existed before may be gone.
			$page = min( $page, max( 1, (int) ceil( $total / DeliveryWorkQuery::PER_PAGE ) ) );
			$rows = $this->query->page( $stages, $page );
		}

		$back = StaffReturn::to( StaffReturn::WORK, [ 'stage' => $stage, 's' => $search, 'paged' => $page > 1 ? $page : '' ] );

		AdminPageLayout::open_page( 'cetech-de-work' );
		$this->actions->notices()->render_notices();
		AdminPageLayout::render_page_header(
			__( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ),
			__( 'Delivery Work', 'cetech-woocommerce-delivery-engine' ),
			__( 'Orders that still need something from the shop. Start at the top. Each button opens the next step of that order.', 'cetech-woocommerce-delivery-engine' ),
			null,
			[
				'label' => __( 'Plan the day', 'cetech-woocommerce-delivery-engine' ),
				'url'   => TodaysDeliveriesPage::url(),
			]
		);

		$this->render_problems();
		do_action( self::NOTICES_ACTION );
		$this->render_tabs( $stage, $search, $counts );
		$this->render_search( $search );

		if ( '' === $search && 1 === $page && in_array( $stage, [ '', DeliveryJourney::STAGE_NEW ], true ) ) {
			$orders = $this->awaiting->list();
		}

		if ( [] === $rows && [] === $orders ) {
			$this->render_empty( $stage, $search );
			AdminPageLayout::close_page();
			return;
		}

		$names = $this->rider_names( $rows );

		echo '<ol class="cetech-de-work-list" start="' . esc_attr( (string) ( ( $page - 1 ) * DeliveryWorkQuery::PER_PAGE + 1 ) ) . '">';
		$this->render_rows( array_filter( $rows, static fn ( DeliveryWorkRow $row ): bool => DeliveryJourney::STAGE_PROBLEM === $row->journey->stage ), $back, $names );
		foreach ( $orders as $order ) {
			$this->render_order( $order, $back );
		}
		$this->render_rows( array_filter( $rows, static fn ( DeliveryWorkRow $row ): bool => DeliveryJourney::STAGE_PROBLEM !== $row->journey->stage ), $back, $names );
		echo '</ol>';

		$this->render_pages( $back, $page, $total );
		AdminPageLayout::close_page();
	}

	/** Paid orders that got no record are not in any list, so say so here. */
	private function render_problems(): void {
		$count = $this->creation_issues->count();

		if ( $count < 1 ) {
			return;
		}

		AdminPageLayout::render_warning(
			/* translators: %d: number of orders */
			sprintf( _n( '%d paid order is missing from this list', '%d paid orders are missing from this list', $count, 'cetech-woocommerce-delivery-engine' ), $count ),
			__( 'Its delivery record could not be made. Try again on the next page. The order then appears here.', 'cetech-woocommerce-delivery-engine' ),
			__( 'Repair this now', 'cetech-woocommerce-delivery-engine' ),
			add_query_arg( 'page', NeedsAttentionPage::SLUG, admin_url( 'admin.php' ) )
		);
	}

	/**
	 * @param array<string, int> $counts
	 */
	private function render_tabs( string $stage, string $search, array $counts ): void {
		echo '<nav class="cetech-de-work-tabs" aria-label="' . esc_attr__( 'Steps of the work', 'cetech-woocommerce-delivery-engine' ) . '"><ul>';

		foreach ( array_merge( [ '' ], DeliveryJourney::OPEN_STAGES ) as $tab ) {
			$count   = '' === $tab ? array_sum( $counts ) : $counts[ $tab ];
			$current = $tab === $stage && '' === $search;
			printf(
				'<li><a class="cetech-de-work-tab%1$s" href="%2$s"%3$s>%4$s <span class="cetech-de-work-count">%5$s</span></a></li>',
				$current ? ' is-current' : '',
				esc_url( self::url( $tab ) ),
				$current ? ' aria-current="page"' : '',
				esc_html( '' === $tab ? __( 'All', 'cetech-woocommerce-delivery-engine' ) : DeliveryTaskText::stage( $tab ) ),
				esc_html( (string) $count )
			);
		}

		echo '</ul></nav>';
	}

	private function render_search( string $search ): void {
		echo '<form method="get" class="cetech-de-work-search" role="search" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<label for="cetech-de-work-search">' . esc_html__( 'Find an order, finished ones too', 'cetech-woocommerce-delivery-engine' ) . '</label> ';
		echo '<input type="search" id="cetech-de-work-search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Order number, name or phone', 'cetech-woocommerce-delivery-engine' ) . '" /> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Find', 'cetech-woocommerce-delivery-engine' ) . '</button>';

		if ( '' !== $search ) {
			echo ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Show all open work', 'cetech-woocommerce-delivery-engine' ) . '</a>';
		}

		echo '</form>';
	}

	private function render_empty( string $stage, string $search ): void {
		$order = '' === $search || ! function_exists( 'wc_get_order' ) ? null : wc_get_order( ( new OrderFinder() )->by_number( $search ) );

		if ( $order instanceof \WC_Order ) {
			$may_open = current_user_can( 'edit_shop_orders' );
			AdminPageLayout::render_empty_state(
				/* translators: %s: order number */
				sprintf( __( 'Order %s has no delivery or pickup here.', 'cetech-woocommerce-delivery-engine' ), $order->get_order_number() ),
				__( 'That is right while it is not paid, or when nothing in it has to be delivered. The order itself says more.', 'cetech-woocommerce-delivery-engine' ),
				$may_open ? __( 'Open the order', 'cetech-woocommerce-delivery-engine' ) : '',
				$may_open ? (string) $order->get_edit_order_url() : ''
			);
			return;
		}

		if ( '' !== $search ) {
			AdminPageLayout::render_empty_state(
				__( 'No delivery or pickup matches.', 'cetech-woocommerce-delivery-engine' ),
				__( 'Check the number, or try the customer\'s name or phone number.', 'cetech-woocommerce-delivery-engine' )
			);
			return;
		}

		if ( '' !== $stage ) {
			AdminPageLayout::render_empty_state(
				/* translators: %s: name of a list, such as To pack */
				sprintf( __( 'Nothing is under "%s" now.', 'cetech-woocommerce-delivery-engine' ), DeliveryTaskText::stage( $stage ) ),
				__( 'Look at all open work to see what is waiting elsewhere.', 'cetech-woocommerce-delivery-engine' ),
				__( 'Show all open work', 'cetech-woocommerce-delivery-engine' ),
				self::url()
			);
			return;
		}

		AdminPageLayout::render_empty_state(
			__( 'All work is done.', 'cetech-woocommerce-delivery-engine' ),
			__( 'New orders appear here by themselves once they are paid, or placed with cash on delivery.', 'cetech-woocommerce-delivery-engine' )
		);
	}

	/**
	 * @param array<int, DeliveryWorkRow> $rows
	 * @param array<int, string>          $names
	 */
	private function render_rows( array $rows, StaffReturn $back, array $names ): void {
		foreach ( $rows as $row ) {
			$shipment  = $row->shipment;
			$journey   = $row->journey;
			$reference = ShipmentPresentation::staff_reference( $shipment );

			echo '<li class="cetech-de-work-row" id="' . esc_attr( StaffReturn::row_id( $shipment->id ) ) . '" tabindex="-1">';
			echo '<div class="cetech-de-work-what"><span class="cetech-de-stage cetech-de-stage--' . esc_attr( $journey->stage ) . '">' . esc_html( DeliveryTaskText::stage( $journey->stage ) ) . '</span>';
			echo '<strong class="cetech-de-work-title">' . esc_html( self::title( $row->order_number, $row->customer_label ) ) . '</strong>';
			echo '<span class="cetech-de-work-place">' . esc_html( implode( ' · ', array_filter( [ $reference, self::destination( $row ) ] ) ) ) . '</span></div>';
			echo '<div class="cetech-de-work-items">' . esc_html( self::goods( $row ) );
			if ( null !== $row->unpaid_amount && ! $journey->is_cancelled() ) {
				/* translators: %s: amount of money */
				echo '<br /><strong>' . esc_html( sprintf( __( 'Not paid yet: %s for the whole order', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::amount( $row->unpaid_amount, $shipment->currency_code ) ) ) . '</strong>';
			}
			echo '</div>';
			echo '<div class="cetech-de-work-now"><span>' . esc_html( DeliveryTaskText::position( $journey ) ) . '</span><span class="description">' . esc_html( DeliveryTaskText::holder( $journey, $names[ $shipment->id ] ?? '' ) ) . '</span></div>';
			echo '<div class="cetech-de-work-go"><a class="button' . ( $journey->is_waiting() || $journey->is_finished() ? '' : ' button-primary' ) . '" href="' . esc_url( $back->shipment_url( $shipment->id ) ) . '">' . esc_html( DeliveryTaskText::open_button( $journey ) ) . '<span class="screen-reader-text"> ' . esc_html( $reference ) . '</span></a></div>';
			echo '</li>';
		}
	}

	/**
	 * A cash on delivery order that has no record yet. Checking it is its first step too.
	 *
	 * @param array{order_id: int, order_number: string, url: string, payment_method_label: string, title: string, detail: string} $item
	 */
	private function render_order( array $item, StaffReturn $back ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $item['order_id'] ) : null;
		$name  = $order instanceof \WC_Order ? trim( (string) $order->get_formatted_billing_full_name() ) : '';

		echo '<li class="cetech-de-work-row">';
		echo '<div class="cetech-de-work-what"><span class="cetech-de-stage cetech-de-stage--new">' . esc_html( DeliveryTaskText::stage( DeliveryJourney::STAGE_NEW ) ) . '</span><strong class="cetech-de-work-title">' . esc_html( self::title( $item['order_number'], $name ) ) . '</strong></div>';
		echo '<div class="cetech-de-work-items">' . esc_html( $order instanceof \WC_Order ? self::ordered_goods( $order ) : '' ) . '<br /><strong>' . esc_html( $item['payment_method_label'] ) . '</strong></div>';
		echo '<div class="cetech-de-work-now"><span>' . esc_html( DeliveryTaskText::step( DeliveryJourney::CHECK ) ) . '</span><span class="description">' . esc_html__( 'Nobody has started on this order. It is your turn.', 'cetech-woocommerce-delivery-engine' ) . '</span></div>';
		echo '<div class="cetech-de-work-go"><a class="button button-primary" href="' . esc_url( $back->create_url( $item['order_id'] ) ) . '">' . esc_html( DeliveryTaskText::step( DeliveryJourney::CHECK ) ) . '<span class="screen-reader-text"> ' . esc_html( $item['order_number'] ) . '</span></a></div>';
		echo '</li>';
	}

	private function render_pages( StaffReturn $back, int $page, int $total ): void {
		$pages = (int) ceil( $total / DeliveryWorkQuery::PER_PAGE );

		if ( $pages < 2 ) {
			return;
		}

		$link = static fn ( int $to ): string => StaffReturn::to( StaffReturn::WORK, [ 'paged' => $to ] + $back->filters )->url();

		echo '<nav class="cetech-de-work-pages" aria-label="' . esc_attr__( 'Pages of the list', 'cetech-woocommerce-delivery-engine' ) . '">';
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( $link( $page - 1 ) ) . '">' . esc_html__( 'Earlier page', 'cetech-woocommerce-delivery-engine' ) . '</a> ';
		}
		/* translators: 1: page number, 2: number of pages */
		echo '<span>' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'cetech-woocommerce-delivery-engine' ), $page, $pages ) ) . '</span>';
		if ( $page < $pages ) {
			echo ' <a class="button" href="' . esc_url( $link( $page + 1 ) ) . '">' . esc_html__( 'Next page', 'cetech-woocommerce-delivery-engine' ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * @param list<DeliveryWorkRow> $rows
	 *
	 * @return array<int, string>
	 */
	private function rider_names( array $rows ): array {
		$ids   = array_map( static fn ( DeliveryWorkRow $row ): int => $row->shipment->id, $rows );
		$names = [] === $ids ? [] : apply_filters( self::RIDERS_FILTER, [], $ids );

		return is_array( $names ) ? $names : [];
	}

	/** The same for an order with and without a shipment, because staff know the order number. */
	private static function title( string $order_number, string $customer ): string {
		/* translators: %s: order number */
		$order = sprintf( __( 'Order %s', 'cetech-woocommerce-delivery-engine' ), $order_number );

		return '' === $customer ? $order : $order . ' · ' . $customer;
	}

	private static function destination( DeliveryWorkRow $row ): string {
		if ( $row->shipment->isPickup() ) {
			return ShipmentPresentation::delivery_option_label( $row->shipment );
		}

		return null === $row->contact ? '' : implode( ', ', $row->contact->address_lines );
	}

	private static function goods( DeliveryWorkRow $row ): string {
		return self::goods_text( array_map( static fn ( ShipmentItem $item ): array => [ $item->quantity, $item->product_name_snapshot ], $row->items ) );
	}

	private static function ordered_goods( \WC_Order $order ): string {
		return self::goods_text( array_map( static fn ( $item ): array => [ $item->get_quantity(), $item->get_name() ], array_values( $order->get_items() ) ) );
	}

	/**
	 * @param list<array{0: int|float, 1: string}> $goods Quantity and name.
	 */
	private static function goods_text( array $goods ): string {
		$lines = [];

		foreach ( array_slice( $goods, 0, self::LISTED_ITEMS ) as [ $quantity, $name ] ) {
			$lines[] = $quantity . ' × ' . ( '' !== trim( $name ) ? trim( $name ) : __( 'Item unavailable', 'cetech-woocommerce-delivery-engine' ) );
		}

		$more = count( $goods ) - self::LISTED_ITEMS;

		if ( $more > 0 ) {
			/* translators: %d: number of products */
			$lines[] = sprintf( _n( 'and %d more product', 'and %d more products', $more, 'cetech-woocommerce-delivery-engine' ), $more );
		}

		return implode( ', ', $lines );
	}
}
