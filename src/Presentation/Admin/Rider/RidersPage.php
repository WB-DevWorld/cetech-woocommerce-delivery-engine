<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Rider;

use CetechDeliveryEngine\Application\Rider\RiderDeliveryService;
use CetechDeliveryEngine\Application\Rider\RiderLinks;
use CetechDeliveryEngine\Application\Shipment\DayDeliveriesQuery;
use CetechDeliveryEngine\Application\Shipment\DeliveryContact;
use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Domain\Rider\Rider;
use CetechDeliveryEngine\Domain\Rider\RiderDelivery;
use CetechDeliveryEngine\Domain\Rider\RiderStore;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminFormHelper;
use CetechDeliveryEngine\Presentation\Admin\AdminMenu;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\DeliveryLabelPage;
use CetechDeliveryEngine\Presentation\Admin\DeliveryWorkPage;
use CetechDeliveryEngine\Presentation\Admin\SetupWizardPage;
use CetechDeliveryEngine\Presentation\Admin\ShipmentGuide;
use CetechDeliveryEngine\Presentation\Admin\ShipmentsPage;
use CetechDeliveryEngine\Presentation\Admin\StaffReturn;
use CetechDeliveryEngine\Presentation\Rider\RiderPage;

/** Delivery Engine → Riders: who delivers for the shop, their links, their deliveries and their cash. */
final class RidersPage {

	public const SLUG = 'cetech-delivery-engine-riders';

	/** It shows customers' addresses and gives them to riders, so it needs the same right as Shipments. */
	public const CAPABILITY = 'manage_shipments';

	private const ACTION = 'cetech_de_riders';

	private const LIMIT = 300;

	public function __construct(
		private readonly RiderStore $riders,
		private readonly RiderLinks $links,
		private readonly RiderDeliveryService $service,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentWorkspaceQuery $workspace,
		private readonly AdminActionHandler $actions,
		private readonly bool $labels = false
	) {
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_menu' ], 20 );
		add_action( 'admin_init', [ $this, 'handle_actions' ] );
		add_action( ShipmentsPage::DETAIL_PANELS_ACTION, [ $this, 'render_shipment_panel' ], 10, 2 );
		add_action( ShipmentGuide::TASK_TOOLS_ACTION, [ $this, 'render_task_tool' ], 10, 2 );
		add_filter( DeliveryWorkPage::RIDERS_FILTER, [ $this, 'add_rider_names' ], 10, 2 );
	}

	public function add_menu(): void {
		if ( AdminPageAccess::current_user_is_restricted() || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$parent = isset( $GLOBALS['admin_page_hooks'][ AdminMenu::PARENT_SLUG ] ) ? AdminMenu::PARENT_SLUG : SetupWizardPage::SLUG;
		$title  = __( 'Riders', 'cetech-woocommerce-delivery-engine' );
		add_submenu_page( $parent, $title, $title, self::CAPABILITY, self::SLUG, [ $this, 'render' ] );
	}

	public static function url( int $rider_id = 0 ): string {
		return add_query_arg( [ 'page' => self::SLUG ] + ( $rider_id > 0 ? [ 'rider' => $rider_id ] : [] ), admin_url( 'admin.php' ) );
	}

	public function handle_actions(): void {
		if ( ! $this->actions->verify_post( self::ACTION, self::ACTION, self::CAPABILITY, self::SLUG ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$post = wp_unslash( $_POST );
		$id   = absint( self::text( $post, 'rider_id' ) );
		$back = absint( self::text( $post, 'back_to_rider' ) );
		if ( $id > 0 && null === $this->riders->rider( $id ) ) {
			$this->answer( false, __( 'That rider could not be found.', 'cetech-woocommerce-delivery-engine' ), 0 );
		}
		match ( self::text( $post, 'do' ) ) {
			'add'        => $this->save( 0, $post ),
			'save'       => $this->save( $id, $post ),
			'link'       => $this->start_link( $id, absint( self::text( $post, 'days' ) ) ),
			'stop_link'  => $this->stop_link( $id ),
			'assign'     => $this->assign( $id, $post, $back ),
			'take_back'  => $this->take_back( absint( self::text( $post, 'shipment_id' ) ), $back ),
			'correct'    => $this->correct( $id, absint( self::text( $post, 'shipment_id' ) ), self::text( $post, 'amount' ) ),
			'hand_in'    => $this->hand_in( $id, $post ),
			default      => $this->answer( false, __( 'Nothing was changed.', 'cetech-woocommerce-delivery-engine' ), $id ),
		};
	}

	/** @param array<string, mixed> $post */
	private function save( int $id, array $post ): void {
		$name  = sanitize_text_field( self::text( $post, 'rider_name' ) );
		$phone = sanitize_text_field( self::text( $post, 'rider_phone' ) );
		if ( '' === $name || mb_strlen( $name ) > Rider::NAME_MAX || mb_strlen( $phone ) > Rider::PHONE_MAX ) {
			$this->answer( false, __( 'Enter the rider’s name.', 'cetech-woocommerce-delivery-engine' ), $id );
		}
		if ( 0 === $id ) {
			$id = $this->riders->add( $name, $phone );
			$this->answer( true, __( 'The rider was added. Make a link for them next.', 'cetech-woocommerce-delivery-engine' ), $id );
		}
		$this->riders->update( $id, $name, $phone, '1' === self::text( $post, 'active' ) );
		$this->answer( true, __( 'The rider was saved.', 'cetech-woocommerce-delivery-engine' ), $id );
	}

	private function start_link( int $id, int $days ): void {
		$made = null !== $this->links->start( $id, $days );
		$this->answer( $made, $made ? __( 'The new link is ready. An earlier link of this rider no longer works.', 'cetech-woocommerce-delivery-engine' ) : __( 'No link was made. Is the rider still active?', 'cetech-woocommerce-delivery-engine' ), $id );
	}

	private function stop_link( int $id ): void {
		$this->links->stop( $id );
		$this->answer( true, __( 'The link was stopped. It no longer opens anything.', 'cetech-woocommerce-delivery-engine' ), $id );
	}

	/** @param array<string, mixed> $post */
	private function assign( int $id, array $post, int $back ): void {
		$ids   = isset( $post['shipment_ids'] ) && is_array( $post['shipment_ids'] ) ? array_slice( array_values( array_filter( array_map( 'absint', $post['shipment_ids'] ) ) ), 0, self::LIMIT ) : [];
		$rider = $this->riders->rider( $id );
		if ( null === $rider || ! $rider->active ) {
			$this->answer( false, __( 'Choose a rider first.', 'cetech-woocommerce-delivery-engine' ), $back );
		}
		if ( [] === $ids ) {
			$this->answer( false, __( 'Tick at least one delivery first.', 'cetech-woocommerce-delivery-engine' ), $back );
		}
		$given = 0;
		$open  = DayDeliveriesQuery::open_statuses();
		foreach ( $this->shipments->findByIds( $ids ) as $shipment ) {
			if ( ! $shipment->isPickup() && in_array( $shipment->status, $open, true ) && $this->riders->assign( $shipment->id, $rider->id, get_current_user_id() ) ) {
				++$given;
			}
		}
		$missed = count( $ids ) - $given;
		/* translators: 1: number of deliveries, 2: rider's name */
		$text = sprintf( _n( '%2$s has %1$d more delivery.', '%2$s has %1$d more deliveries.', $given, 'cetech-woocommerce-delivery-engine' ), $given, $rider->name );
		if ( $missed > 0 ) {
			/* translators: %d: number of deliveries */
			$text .= ' ' . sprintf( _n( '%d was not given: it is finished, or cash was already recorded for it.', '%d were not given: they are finished, or cash was already recorded for them.', $missed, 'cetech-woocommerce-delivery-engine' ), $missed );
		}
		$this->answer( $given > 0, $text, $back );
	}

	private function take_back( int $shipment_id, int $back ): void {
		$done = $this->riders->unassign( $shipment_id );
		$this->answer( $done, $done ? __( 'The delivery was taken back. The rider no longer sees it.', 'cetech-woocommerce-delivery-engine' ) : __( 'Not changed: cash was already recorded for this delivery.', 'cetech-woocommerce-delivery-engine' ), $back );
	}

	private function correct( int $id, int $shipment_id, string $typed ): void {
		$amount = RiderDeliveryService::parse_amount( $typed );
		$before = $this->riders->delivery( $shipment_id );
		if ( null === $amount || null === $before || $amount > (float) $before->cash_due ) {
			$this->answer( false, __( 'Not changed. Enter an amount between 0 and what the customer had to pay.', 'cetech-woocommerce-delivery-engine' ), $id );
		}
		$done = $this->riders->correct_cash( $shipment_id, $id, RiderDeliveryService::decimal( $amount ) );
		$this->answer( $done, $done ? __( 'The amount was corrected.', 'cetech-woocommerce-delivery-engine' ) : __( 'Not changed. The amount is already the same, or the cash was already received.', 'cetech-woocommerce-delivery-engine' ), $id );
	}

	/** @param array<string, mixed> $post */
	private function hand_in( int $id, array $post ): void {
		$amounts = [];
		foreach ( isset( $post['amounts'] ) && is_array( $post['amounts'] ) ? $post['amounts'] : [] as $shipment_id => $amount ) {
			if ( is_string( $amount ) && 1 === preg_match( '/\A[0-9]{1,12}(\.[0-9]{1,6})?\z/D', $amount ) ) {
				$amounts[ absint( $shipment_id ) ] = $amount;
			}
		}
		$marked = $this->riders->hand_in( $id, $amounts, get_current_user_id() );
		$text   = $marked === count( $amounts ) && $marked > 0
			? __( 'The cash is marked as received. The orders themselves are not changed: set an order to paid or completed as you do now.', 'cetech-woocommerce-delivery-engine' )
			: __( 'An amount changed while this page was open, so not everything was marked. Check the list and the money again.', 'cetech-woocommerce-delivery-engine' );
		$this->answer( $marked === count( $amounts ) && $marked > 0, $text, $id );
	}

	private function answer( bool $good, string $text, int $rider_id ): never {
		$good ? $this->actions->notices()->flash_success( $text ) : $this->actions->notices()->flash_error( $text );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$shipment_id = isset( $_POST['back_to_shipment'] ) ? absint( wp_unslash( (string) $_POST['back_to_shipment'] ) ) : 0;
		if ( $shipment_id > 0 ) {
			// Given from the shipment's own page: stay with that shipment.
			$this->actions->redirect( ShipmentsPage::SLUG, [ 'shipment' => (string) $shipment_id ] + StaffReturn::from_request()->args() );
		}
		$this->actions->redirect( self::SLUG, $rider_id > 0 ? [ 'rider' => (string) $rider_id ] : [] );
	}

	public function render(): void {
		AdminPageAccess::require_capability( self::CAPABILITY );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses what to show.
		$rider = isset( $_GET['rider'] ) ? $this->riders->rider( absint( wp_unslash( (string) $_GET['rider'] ) ) ) : null;
		AdminPageLayout::open_page( 'cetech-de-riders' );
		$this->actions->notices()->render_notices();
		null === $rider ? $this->render_overview() : $this->render_rider( $rider );
		AdminPageLayout::close_page();
	}

	private function render_overview(): void {
		$riders = $this->riders->riders();
		AdminPageLayout::render_page_header(
			__( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ),
			__( 'Riders', 'cetech-woocommerce-delivery-engine' ),
			__( 'Give deliveries to your riders. Each rider opens a private link on their phone and sees only their own deliveries.', 'cetech-woocommerce-delivery-engine' )
		);
		if ( [] !== $riders ) {
			$this->render_unassigned( $riders );
		}

		AdminPageLayout::open_section( __( 'Your riders', 'cetech-woocommerce-delivery-engine' ) );
		if ( [] !== $riders ) {
			self::open_table( [ __( 'Rider', 'cetech-woocommerce-delivery-engine' ), __( 'Phone', 'cetech-woocommerce-delivery-engine' ), __( 'Link', 'cetech-woocommerce-delivery-engine' ), __( 'Cash to hand in', 'cetech-woocommerce-delivery-engine' ) ] );
			foreach ( $riders as $rider ) {
				echo '<tr><td><a href="' . esc_url( self::url( $rider->id ) ) . '"><strong>' . esc_html( $rider->name ) . '</strong></a></td><td>' . esc_html( $rider->phone ) . '</td><td>' . esc_html( $this->link_state( $rider ) ) . '</td><td>' . esc_html( self::sum( $this->service->cash_held( $rider ) ) ) . '</td></tr>';
			}
			self::close_table();
		}
		echo '<h3>' . esc_html__( 'Add a rider', 'cetech-woocommerce-delivery-engine' ) . '</h3>';
		$this->open_form( 'add' );
		self::rider_fields( '', '' );
		submit_button( __( 'Add rider', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';
		AdminPageLayout::close_section();
	}

	/** @param list<Rider> $riders */
	private function render_unassigned( array $riders ): void {
		$open  = $this->shipments->findDeliveries( DayDeliveriesQuery::open_statuses(), self::LIMIT );
		$taken = $this->riders->deliveries( array_map( static fn ( Shipment $shipment ): int => $shipment->id, $open ) );
		$free  = array_reverse( array_values( array_filter( $open, static fn ( Shipment $shipment ): bool => ! isset( $taken[ $shipment->id ] ) ) ) );

		AdminPageLayout::open_section( __( 'Deliveries without a rider', 'cetech-woocommerce-delivery-engine' ), __( 'A rider sees the address and phone number once a delivery is marked Dispatched. Before that they see only the order number.', 'cetech-woocommerce-delivery-engine' ) );
		if ( [] === $free ) {
			echo '<p>' . esc_html__( 'Every open delivery has a rider.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			AdminPageLayout::close_section();

			return;
		}
		$orders = $this->workspace->orders_for( $free );
		$this->open_form( 'assign' );
		self::open_table( [ '', __( 'Order', 'cetech-woocommerce-delivery-engine' ), __( 'Deliver to', 'cetech-woocommerce-delivery-engine' ), __( 'Status', 'cetech-woocommerce-delivery-engine' ) ] );
		foreach ( $free as $shipment ) {
			$order  = $orders[ $shipment->order_id ] ?? null;
			$number = $this->workspace->order_number( $shipment, $order );
			/* translators: %s: order number */
			echo '<tr><td><input type="checkbox" name="shipment_ids[]" value="' . esc_attr( (string) $shipment->id ) . '" aria-label="' . esc_attr( sprintf( __( 'Choose order %s', 'cetech-woocommerce-delivery-engine' ), $number ) ) . '" /></td>';
			echo '<td>' . self::shipment_link( $shipment, $number ) . '</td><td>' . esc_html( null === $order ? '—' : implode( ', ', DeliveryContact::from_order( $order )->address_lines ) ) . '</td><td>' . esc_html( StationDeliveryOptions::status_label( $shipment ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in shipment_link().
		}
		self::close_table();
		self::rider_select( $riders, 0 );
		submit_button( __( 'Give to this rider', 'cetech-woocommerce-delivery-engine' ), 'primary', 'submit', false );
		echo '</form>';
		AdminPageLayout::close_section();
	}

	private function render_rider( Rider $rider ): void {
		AdminPageLayout::render_page_header(
			__( 'Riders', 'cetech-woocommerce-delivery-engine' ),
			$rider->name,
			$rider->active ? $this->link_state( $rider ) : __( 'Not active', 'cetech-woocommerce-delivery-engine' ),
			null,
			[ 'label' => __( 'All riders', 'cetech-woocommerce-delivery-engine' ), 'url' => self::url() ]
		);
		if ( $rider->active ) {
			$this->render_link( $rider );
		}
		$records   = $this->riders->deliveries_of( $rider->id, self::LIMIT );
		$held      = $this->riders->cash_held( $rider->id );
		$shipments = $this->shipments->findByIds( array_keys( $records + $held ) );
		$orders    = $this->workspace->orders_for( array_values( $shipments ) );
		$this->render_deliveries( $rider, array_intersect_key( $shipments, $records ), $orders );
		$this->render_cash( $rider, $held, $shipments, $orders );

		AdminPageLayout::open_section( __( 'Details', 'cetech-woocommerce-delivery-engine' ) );
		$this->open_form( 'save', $rider->id );
		self::rider_fields( $rider->name, $rider->phone );
		echo '<p><label><input type="checkbox" name="active" value="1" ' . checked( $rider->active, true, false ) . ' /> ' . esc_html__( 'Delivers for the shop. Untick this when the rider leaves: their link stops at once.', 'cetech-woocommerce-delivery-engine' ) . '</label></p>';
		submit_button( __( 'Save', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';
		AdminPageLayout::close_section();
	}

	private function render_link( Rider $rider ): void {
		AdminPageLayout::open_section( __( 'Private link', 'cetech-woocommerce-delivery-engine' ), __( 'Whoever has this link sees the rider’s deliveries, so send it to the rider only. If a phone is lost, stop the link.', 'cetech-woocommerce-delivery-engine' ) );
		$url = $this->links->url( $rider );
		if ( null !== $url ) {
			echo '<p><label for="cetech-de-rider-link">' . esc_html__( 'Link', 'cetech-woocommerce-delivery-engine' ) . '</label><br /><input type="text" readonly class="large-text code" id="cetech-de-rider-link" value="' . esc_attr( $url ) . '" onfocus="this.select()" /></p>';
			$phone = DeliveryContact::international_digits( $rider->phone, self::shop_calling_code() );
			if ( '' !== $phone ) {
				/* translators: %s: link */
				$text = sprintf( __( 'Your deliveries: %s', 'cetech-woocommerce-delivery-engine' ), $url );
				echo '<p><a class="button button-primary" target="_blank" rel="noopener noreferrer" href="' . esc_url( 'https://wa.me/' . $phone . '?text=' . rawurlencode( $text ) ) . '">' . esc_html__( 'Send on WhatsApp', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
			}
			$this->open_form( 'stop_link', $rider->id );
			submit_button( __( 'Stop this link', 'cetech-woocommerce-delivery-engine' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		$this->open_form( 'link', $rider->id );
		echo '<p><label for="cetech-de-rider-days">' . esc_html__( 'A new link works for', 'cetech-woocommerce-delivery-engine' ) . '</label> <select id="cetech-de-rider-days" name="days">';
		foreach ( RiderLinks::DAYS as $days ) {
			/* translators: %d: number of days */
			echo '<option value="' . esc_attr( (string) $days ) . '">' . esc_html( sprintf( _n( '%d day', '%d days', $days, 'cetech-woocommerce-delivery-engine' ), $days ) ) . '</option>';
		}
		echo '</select> ';
		submit_button( null === $url ? __( 'Make a link', 'cetech-woocommerce-delivery-engine' ) : __( 'Replace with a new link', 'cetech-woocommerce-delivery-engine' ), null === $url ? 'primary' : 'secondary', 'submit', false );
		echo '</p></form>';
		AdminPageLayout::close_section();
	}

	/**
	 * @param array<int, Shipment>  $shipments
	 * @param array<int, \WC_Order> $orders
	 */
	private function render_deliveries( Rider $rider, array $shipments, array $orders ): void {
		$open = DayDeliveriesQuery::open_statuses();
		$rows = array_filter( $shipments, static fn ( Shipment $shipment ): bool => in_array( $shipment->status, $open, true ) );
		ksort( $rows );
		AdminPageLayout::open_section( __( 'Open deliveries', 'cetech-woocommerce-delivery-engine' ) );
		if ( [] === $rows ) {
			echo '<p>' . esc_html__( 'None.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		} else {
			self::open_table( [ __( 'Order', 'cetech-woocommerce-delivery-engine' ), __( 'Deliver to', 'cetech-woocommerce-delivery-engine' ), __( 'Status', 'cetech-woocommerce-delivery-engine' ), '' ] );
			foreach ( $rows as $shipment ) {
				$order = $orders[ $shipment->order_id ] ?? null;
				echo '<tr><td>' . self::shipment_link( $shipment, $this->workspace->order_number( $shipment, $order ) ) . '</td><td>' . esc_html( null === $order ? '—' : implode( ', ', DeliveryContact::from_order( $order )->address_lines ) ) . '</td><td>' . esc_html( StationDeliveryOptions::status_label( $shipment ) ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in shipment_link().
				$this->open_form( 'take_back', $rider->id, $rider->id );
				echo '<input type="hidden" name="shipment_id" value="' . esc_attr( (string) $shipment->id ) . '" />';
				submit_button( __( 'Take back', 'cetech-woocommerce-delivery-engine' ), 'small', 'submit', false );
				echo '</form></td></tr>';
			}
			self::close_table();
			if ( $this->labels ) {
				DeliveryLabelPage::render_list_button( array_keys( $rows ) );
			}
		}
		AdminPageLayout::close_section();
	}

	/**
	 * @param array<int, RiderDelivery> $held
	 * @param array<int, Shipment>      $shipments
	 * @param array<int, \WC_Order>     $orders
	 */
	private function render_cash( Rider $rider, array $held, array $shipments, array $orders ): void {
		AdminPageLayout::open_section( __( 'Cash to hand in', 'cetech-woocommerce-delivery-engine' ), __( 'What the rider says they collected. Count the money before you mark it as received.', 'cetech-woocommerce-delivery-engine' ) );
		if ( [] === $held ) {
			echo '<p>' . esc_html__( 'None.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			AdminPageLayout::close_section();

			return;
		}
		self::open_table( [ __( 'Order', 'cetech-woocommerce-delivery-engine' ), __( 'Had to pay', 'cetech-woocommerce-delivery-engine' ), __( 'Collected', 'cetech-woocommerce-delivery-engine' ), __( 'Recorded', 'cetech-woocommerce-delivery-engine' ), __( 'Correct the amount', 'cetech-woocommerce-delivery-engine' ) ] );
		foreach ( $held as $id => $record ) {
			$shipment = $shipments[ $id ] ?? null;
			$number   = null === $shipment ? '#' . $id : $this->workspace->order_number( $shipment, $orders[ $shipment->order_id ] ?? null );
			echo '<tr><td>' . ( null === $shipment ? esc_html( $number ) : self::shipment_link( $shipment, $number ) ) . '</td><td>' . esc_html( RiderPage::money( (float) $record->cash_due, $record->currency_code ) ) . '</td><td>' . esc_html( RiderPage::money( (float) $record->cash_collected, $record->currency_code ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in shipment_link().
			if ( $record->short_by() > 0 ) {
				/* translators: %s: amount of money */
				echo '<br /><strong>' . esc_html( sprintf( __( '%s too little', 'cetech-woocommerce-delivery-engine' ), RiderPage::money( $record->short_by(), $record->currency_code ) ) ) . '</strong>';
			}
			echo '</td><td>' . esc_html( get_date_from_gmt( (string) $record->cash_recorded_at, get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ) ) ) . '</td><td>';
			$this->open_form( 'correct', $rider->id );
			/* translators: %s: order number */
			echo '<input type="hidden" name="shipment_id" value="' . esc_attr( (string) $id ) . '" /><input type="text" inputmode="decimal" style="width:8em" name="amount" value="' . esc_attr( RiderDeliveryService::decimal( (float) $record->cash_collected ) ) . '" aria-label="' . esc_attr( sprintf( __( 'Amount collected for order %s', 'cetech-woocommerce-delivery-engine' ), $number ) ) . '" /> ';
			submit_button( __( 'Correct', 'cetech-woocommerce-delivery-engine' ), 'small', 'submit', false );
			echo '</form></td></tr>';
		}
		self::close_table();
		$this->open_form( 'hand_in', $rider->id );
		foreach ( $held as $id => $record ) {
			echo '<input type="hidden" name="amounts[' . esc_attr( (string) $id ) . ']" value="' . esc_attr( (string) $record->cash_collected ) . '" />';
		}
		/* translators: %s: amount of money */
		submit_button( sprintf( __( 'I received %s', 'cetech-woocommerce-delivery-engine' ), self::sum( $this->service->cash_held( $rider ) ) ), 'primary', 'submit', false );
		echo '</form>';
		AdminPageLayout::close_section();
	}

	/** Giving a parcel to a rider belongs to sending it out, so the open task shows it there. */
	private static function belongs_to_task( mixed $journey ): bool {
		return $journey instanceof DeliveryJourney && ! $journey->is_finished() && in_array( $journey->step, [ DeliveryJourney::SEND, DeliveryJourney::DELIVER ], true );
	}

	/** At any other step the same panel is under the task. */
	public function render_shipment_panel( mixed $shipment, mixed $journey = null ): void {
		if ( ! self::belongs_to_task( $journey ) ) {
			$this->render_rider_of( $shipment );
		}
	}

	public function render_task_tool( mixed $shipment, mixed $journey = null ): void {
		if ( self::belongs_to_task( $journey ) ) {
			$this->render_rider_of( $shipment );
		}
	}

	/**
	 * @param mixed $names
	 * @param mixed $shipment_ids
	 *
	 * @return array<int, string>
	 */
	public function add_rider_names( mixed $names, mixed $shipment_ids ): array {
		$names  = is_array( $names ) ? $names : [];
		$riders = [];

		foreach ( $this->riders->deliveries( is_array( $shipment_ids ) ? array_values( array_map( 'absint', $shipment_ids ) ) : [] ) as $shipment_id => $record ) {
			$riders[ $record->rider_id ] ??= (string) $this->riders->rider( $record->rider_id )?->name;
			if ( '' !== $riders[ $record->rider_id ] ) {
				$names[ $shipment_id ] = $riders[ $record->rider_id ];
			}
		}

		return $names;
	}

	/** On the shipment's own page: who has it, and the cash recorded for it. */
	private function render_rider_of( mixed $shipment ): void {
		if ( ! $shipment instanceof Shipment || $shipment->isPickup() || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$record = $this->riders->delivery( $shipment->id );
		$riders = $this->riders->riders();
		$rider  = null === $record ? null : $this->riders->rider( $record->rider_id );
		$may    = in_array( $shipment->status, DayDeliveriesQuery::open_statuses(), true ) && null === $record?->cash_collected && [] !== $riders;
		if ( null === $record && ! $may ) {
			return;
		}
		AdminPageLayout::open_section( __( 'Rider', 'cetech-woocommerce-delivery-engine' ) );
		if ( null !== $rider ) {
			echo '<p><a href="' . esc_url( self::url( $rider->id ) ) . '">' . esc_html( $rider->name ) . '</a></p>';
		}
		if ( null !== $record?->cash_collected ) {
			/* translators: 1: amount collected, 2: amount that was due */
			$cash = sprintf( __( 'Cash collected: %1$s of %2$s.', 'cetech-woocommerce-delivery-engine' ), RiderPage::money( (float) $record->cash_collected, $record->currency_code ), RiderPage::money( (float) $record->cash_due, $record->currency_code ) );
			echo '<p>' . esc_html( $cash . ' ' . ( null === $record->handed_in_at ? __( 'Not handed in yet.', 'cetech-woocommerce-delivery-engine' ) : __( 'Received by the shop.', 'cetech-woocommerce-delivery-engine' ) ) ) . '</p>';
		}
		if ( $may ) {
			$this->open_form( 'assign' );
			echo '<input type="hidden" name="shipment_ids[]" value="' . esc_attr( (string) $shipment->id ) . '" /><input type="hidden" name="back_to_shipment" value="' . esc_attr( (string) $shipment->id ) . '" />';
			echo StaffReturn::from_request()->field_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped there.
			self::rider_select( $riders, (int) $record?->rider_id );
			submit_button( __( 'Give to this rider', 'cetech-woocommerce-delivery-engine' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		AdminPageLayout::close_section();
	}

	private function link_state( Rider $rider ): string {
		if ( ! $rider->active ) {
			return __( 'Not active', 'cetech-woocommerce-delivery-engine' );
		}

		return $rider->has_link( $this->links->now() ) && null !== $rider->link_expires_at
			/* translators: %s: date and time */
			? sprintf( __( 'Works until %s', 'cetech-woocommerce-delivery-engine' ), wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $rider->link_expires_at->getTimestamp() ) )
			: __( 'No link', 'cetech-woocommerce-delivery-engine' );
	}

	private function open_form( string $do, int $rider_id = 0, int $back = 0 ): void {
		echo '<form method="post" action="' . esc_url( self::url() ) . '">';
		AdminFormHelper::nonce_field( self::ACTION );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="do" value="' . esc_attr( $do ) . '" />';
		if ( $rider_id > 0 ) {
			echo '<input type="hidden" name="rider_id" value="' . esc_attr( (string) $rider_id ) . '" />';
		}
		if ( $back > 0 ) {
			echo '<input type="hidden" name="back_to_rider" value="' . esc_attr( (string) $back ) . '" />';
		}
	}

	private static function rider_fields( string $name, string $phone ): void {
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="cetech-de-rider-name">' . esc_html__( 'Name', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td><input type="text" class="regular-text" id="cetech-de-rider-name" name="rider_name" required maxlength="' . esc_attr( (string) Rider::NAME_MAX ) . '" value="' . esc_attr( $name ) . '" /></td></tr>';
		echo '<tr><th scope="row"><label for="cetech-de-rider-phone">' . esc_html__( 'Phone or WhatsApp number', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td><input type="tel" class="regular-text" id="cetech-de-rider-phone" name="rider_phone" maxlength="' . esc_attr( (string) Rider::PHONE_MAX ) . '" value="' . esc_attr( $phone ) . '" /></td></tr></table>';
	}

	/** @param list<Rider> $riders */
	private static function rider_select( array $riders, int $chosen ): void {
		echo '<label>' . esc_html__( 'Rider', 'cetech-woocommerce-delivery-engine' ) . ' <select name="rider_id" required><option value="">' . esc_html__( 'Choose…', 'cetech-woocommerce-delivery-engine' ) . '</option>';
		foreach ( $riders as $rider ) {
			if ( $rider->active ) {
				echo '<option value="' . esc_attr( (string) $rider->id ) . '"' . selected( $rider->id, $chosen, false ) . '>' . esc_html( $rider->name ) . '</option>';
			}
		}
		echo '</select></label> ';
	}

	private static function shipment_link( Shipment $shipment, string $number ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the page that is open now.
		$back = StaffReturn::to( StaffReturn::RIDERS, [ 'rider' => isset( $_GET['rider'] ) ? absint( wp_unslash( (string) $_GET['rider'] ) ) : '' ] );

		return '<a id="' . esc_attr( StaffReturn::row_id( $shipment->id ) ) . '" href="' . esc_url( $back->shipment_url( $shipment->id ) ) . '">' . esc_html( $number ) . '</a>';
	}

	/** @param array<string, float> $sums */
	private static function sum( array $sums ): string {
		$out = [];
		foreach ( $sums as $currency => $amount ) {
			$out[] = RiderPage::money( $amount, (string) $currency );
		}

		return [] === $out ? RiderPage::money( 0.0, get_woocommerce_currency() ) : implode( ' + ', $out );
	}

	private static function shop_calling_code(): string {
		$countries = WC()->countries;
		$code      = $countries->get_country_calling_code( $countries->get_base_country() );

		return (string) ( is_array( $code ) ? ( $code[0] ?? '' ) : $code );
	}

	/** @param list<string> $headers */
	private static function open_table( array $headers ): void {
		echo '<div class="cetech-de-admin-table-wrap" style="overflow-x:auto"><table class="widefat striped cetech-de-admin-table"><thead><tr>';
		foreach ( $headers as $header ) {
			echo '' === $header ? '<td></td>' : '<th scope="col">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}

	private static function close_table(): void {
		echo '</tbody></table></div>';
	}

	/** @param array<string, mixed> $values */
	private static function text( array $values, string $name ): string {
		return isset( $values[ $name ] ) && is_string( $values[ $name ] ) ? trim( $values[ $name ] ) : '';
	}
}
