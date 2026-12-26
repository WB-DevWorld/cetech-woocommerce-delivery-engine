<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentQuery;
use CetechDeliveryEngine\Application\Shipment\DayDeliveries;
use CetechDeliveryEngine\Application\Shipment\DayDeliveriesQuery;
use CetechDeliveryEngine\Application\Shipment\DayDeliveryRow;
use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentBulkStatusService;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\DeliveryLabelsModule;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;

/**
 * The staff page to run a day of deliveries from: where each goes, how to reach the customer, one
 * status change for many, and a list to print.
 *
 * Shows customer addresses and phone numbers, so it needs the same permission as Shipments.
 */
final class TodaysDeliveriesPage {

	public const SLUG = 'cetech-delivery-engine-today';

	public const ACTION_BULK_STATUS = 'cetech_de_bulk_shipment_status';

	private const BULK_FORM_ID = 'cetech-de-day-form';

	/** More problems than this are counted, not listed, so the notice stays readable. */
	private const LISTED_FAILURES = 10;

	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly DayDeliveriesQuery $query,
		private readonly ShipmentBulkStatusService $bulk,
		private readonly CodAwaitingShipmentQuery $awaiting,
		private readonly AdminActionHandler $actions,
		private readonly DeliveryWorkQuery $work
	) {
	}

	/**
	 * @param int|null $area_id 0 for deliveries without a Delivery Area; null for all.
	 */
	public static function url( string $view = DayDeliveriesQuery::VIEW_TODAY, ?int $area_id = null ): string {
		return add_query_arg( [ 'page' => self::SLUG ] + self::url_args( $view, $area_id ), admin_url( 'admin.php' ) );
	}

	public function handle_actions(): void {
		if ( ! $this->actions->verify_post( self::ACTION_BULK_STATUS, self::ACTION_BULK_STATUS, 'update_shipment_status', self::SLUG ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$ids    = isset( $_POST['shipment_ids'] ) && is_array( $_POST['shipment_ids'] ) ? array_values( array_filter( array_map( 'absint', wp_unslash( $_POST['shipment_ids'] ) ) ) ) : [];
		$target = ShipmentStatus::tryFromMachineCode( isset( $_POST['target_status'] ) ? sanitize_key( wp_unslash( (string) $_POST['target_status'] ) ) : '' );
		$reason = isset( $_POST['status_reason'] ) ? (string) wp_unslash( (string) $_POST['status_reason'] ) : '';
		$args   = self::url_args( self::view_from( $_POST ), self::area_from( $_POST ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$this->apply( $ids, $target, $reason );
		$this->actions->redirect( self::SLUG, $args );
	}

	/**
	 * @param list<int> $ids
	 */
	private function apply( array $ids, ?ShipmentStatus $target, string $reason ): void {
		$notices = $this->actions->notices();

		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) || ! current_user_can( 'manage_shipments' ) ) {
			$notices->flash_error( __( 'You do not have permission to perform this action.', 'cetech-woocommerce-delivery-engine' ) );
			return;
		}

		if ( [] === $ids ) {
			$notices->flash_error( __( 'Tick at least one delivery first.', 'cetech-woocommerce-delivery-engine' ) );
			return;
		}

		if ( null === $target || ! in_array( $target, ShipmentBulkStatusService::targets(), true ) ) {
			$notices->flash_error( __( 'Choose the new status first.', 'cetech-woocommerce-delivery-engine' ) );
			return;
		}

		if ( count( array_unique( $ids ) ) > ShipmentBulkStatusService::LIMIT ) {
			$notices->flash_error(
				/* translators: %d: highest number of deliveries */
				sprintf( __( 'Nothing was changed. Tick at most %d deliveries at a time.', 'cetech-woocommerce-delivery-engine' ), ShipmentBulkStatusService::LIMIT )
			);
			return;
		}

		$result = $this->bulk->change( $ids, $target, $reason, function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : null );

		// Only one notice is kept until the next page, so everything goes into one.
		$parts = [];

		if ( $result->changed > 0 ) {
			$parts[] = sprintf(
				/* translators: 1: number of deliveries, 2: shipment status */
				_n( '%1$d delivery is now "%2$s".', '%1$d deliveries are now "%2$s".', $result->changed, 'cetech-woocommerce-delivery-engine' ),
				$result->changed,
				$target->label()
			);
		}

		if ( $result->unchanged > 0 ) {
			$parts[] = sprintf(
				/* translators: 1: number of deliveries, 2: shipment status */
				_n( '%1$d delivery was already "%2$s".', '%1$d deliveries were already "%2$s".', $result->unchanged, 'cetech-woocommerce-delivery-engine' ),
				$result->unchanged,
				$target->label()
			);
		}

		if ( [] === $result->failures ) {
			$notices->flash_success( implode( ' ', $parts ) );
			return;
		}

		$failed  = count( $result->failures );
		$parts[] = sprintf(
			/* translators: %d: number of deliveries */
			_n( '%d delivery was not changed.', '%d deliveries were not changed.', $failed, 'cetech-woocommerce-delivery-engine' ),
			$failed
		);
		$parts   = array_merge( $parts, array_slice( $result->failures, 0, self::LISTED_FAILURES ) );

		if ( $failed > self::LISTED_FAILURES ) {
			/* translators: %d: number of deliveries */
			$parts[] = sprintf( __( 'And %d more.', 'cetech-woocommerce-delivery-engine' ), $failed - self::LISTED_FAILURES );
		}

		$text = implode( ' ', $parts );
		$result->changed > 0 ? $notices->flash_warning( $text ) : $notices->flash_error( $text );
	}

	public function render(): void {
		AdminPageAccess::require_capability( 'manage_shipments' );

		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'cetech-woocommerce-delivery-engine' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view choice.
		$view = self::view_from( $_GET );
		$area = self::area_from( $_GET );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$day  = $this->query->view( $view, $area );

		AdminPageLayout::open_page( 'cetech-de-day' );
		$this->actions->notices()->render_notices();
		AdminPageLayout::render_page_header(
			__( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ),
			__( "Today's deliveries", 'cetech-woocommerce-delivery-engine' ),
			$this->date_label( $this->query->now()->format( 'Y-m-d' ), 'l j F Y' ),
			null,
			[
				'label' => __( 'Delivery Work', 'cetech-woocommerce-delivery-engine' ),
				'url'   => DeliveryWorkPage::url(),
			]
		);

		$this->render_awaiting_notice();
		$this->render_toolbar( $view, $area, $day );

		if ( $day->truncated ) {
			AdminPageLayout::render_warning(
				__( 'This list is not complete', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %d: number of deliveries */
				sprintf( __( 'Only the newest %d deliveries were looked at. Record what was delivered, so finished work leaves this list, and look for older ones under Shipments.', 'cetech-woocommerce-delivery-engine' ), DayDeliveriesQuery::LIMIT )
			);
		}

		if ( 0 === $day->count() ) {
			$this->render_empty( $view );
			AdminPageLayout::close_page();
			return;
		}

		if ( DayDeliveriesQuery::VIEW_DONE !== $view && DeliveryLabelsModule::is_on( $this->flags ) ) {
			DeliveryLabelPage::render_list_button(
				array_map( static fn ( DayDeliveryRow $row ): int => $row->shipment->id, array_merge( ...array_values( $day->groups ) ) ),
				__( 'Prints a label for each ticked delivery, or for all of them when none is ticked.', 'cetech-woocommerce-delivery-engine' )
			);
		}

		$can_change = DayDeliveriesQuery::VIEW_DONE !== $view && current_user_can( 'update_shipment_status' );

		if ( $can_change ) {
			$this->render_bulk_form( $view, $area );
		}

		$back     = StaffReturn::to( StaffReturn::TODAY, self::url_args( $view, $area ) );
		$journeys = $this->work->journeys( array_map( static fn ( DayDeliveryRow $row ): Shipment => $row->shipment, array_merge( ...array_values( $day->groups ) ) ) );

		foreach ( $day->groups as $group => $rows ) {
			$this->render_group( $group, $rows, $back, $journeys );
		}

		AdminPageLayout::close_page();
	}

	/** Cash on delivery orders get their shipment from staff, so without this they would be missing unseen. */
	private function render_awaiting_notice(): void {
		$count = $this->awaiting->count();

		if ( $count < 1 ) {
			return;
		}

		echo '<div class="cetech-de-day-screen-only">';
		AdminPageLayout::render_warning(
			sprintf(
				/* translators: %d: number of orders */
				_n( '%d cash on delivery order is not in this list yet', '%d cash on delivery orders are not in this list yet', $count, 'cetech-woocommerce-delivery-engine' ),
				$count
			),
			__( 'Check the order first. It then appears here.', 'cetech-woocommerce-delivery-engine' ),
			__( 'Check new orders', 'cetech-woocommerce-delivery-engine' ),
			DeliveryWorkPage::url( DeliveryJourney::STAGE_NEW )
		);
		echo '</div>';
	}

	private function render_toolbar( string $view, ?int $area, DayDeliveries $day ): void {
		$labels = [
			DayDeliveriesQuery::VIEW_TODAY => __( 'To deliver today', 'cetech-woocommerce-delivery-engine' ),
			DayDeliveriesQuery::VIEW_LATER => __( 'Later days', 'cetech-woocommerce-delivery-engine' ),
			DayDeliveriesQuery::VIEW_DONE  => __( 'Delivered today', 'cetech-woocommerce-delivery-engine' ),
		];

		echo '<nav class="nav-tab-wrapper cetech-de-day-screen-only" aria-label="' . esc_attr__( 'Which deliveries', 'cetech-woocommerce-delivery-engine' ) . '">';
		foreach ( $labels as $key => $label ) {
			printf(
				'<a class="nav-tab%1$s" href="%2$s"%3$s>%4$s</a>',
				$key === $view ? ' nav-tab-active' : '',
				esc_url( self::url( $key, $area ) ),
				$key === $view ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		// The chosen area stays in the list when it has no delivery in this view.
		$areas = $day->areas;
		if ( null !== $area && ! isset( $areas[ $area ] ) ) {
			$areas[ $area ] = __( 'Chosen area (nothing here)', 'cetech-woocommerce-delivery-engine' );
		}

		echo '<form method="get" class="cetech-de-list-toolbar cetech-de-day-screen-only" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<input type="hidden" name="view" value="' . esc_attr( $view ) . '" />';
		echo '<label for="cetech-de-day-area">' . esc_html__( 'Area', 'cetech-woocommerce-delivery-engine' ) . '</label>';
		echo '<select id="cetech-de-day-area" name="area"><option value="">' . esc_html__( 'All areas', 'cetech-woocommerce-delivery-engine' ) . '</option>';
		foreach ( $areas as $id => $label ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $area, $id, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<button type="submit" class="button">' . esc_html__( 'Show', 'cetech-woocommerce-delivery-engine' ) . '</button>';

		if ( $day->count() > 0 ) {
			echo '<button type="button" class="button" data-cetech-de-print-day>' . esc_html__( 'Print list', 'cetech-woocommerce-delivery-engine' ) . '</button>';
			echo '<span class="description">' . esc_html__( 'Prints the ticked deliveries, or all of them when none is ticked.', 'cetech-woocommerce-delivery-engine' ) . '</span>';
		}
		echo '</form>';
	}

	private function render_empty( string $view ): void {
		[ $title, $text ] = match ( $view ) {
			DayDeliveriesQuery::VIEW_LATER => [
				__( 'Nothing is promised for a later day.', 'cetech-woocommerce-delivery-engine' ),
				__( 'Deliveries without a fixed day are under "To deliver today".', 'cetech-woocommerce-delivery-engine' ),
			],
			DayDeliveriesQuery::VIEW_DONE => [
				__( 'Nothing has been recorded as delivered today.', 'cetech-woocommerce-delivery-engine' ),
				__( 'Tick a delivery under "To deliver today" and set it to Delivered.', 'cetech-woocommerce-delivery-engine' ),
			],
			default => [
				__( 'Nothing to deliver today.', 'cetech-woocommerce-delivery-engine' ),
				__( 'Paid orders appear here by themselves. Pickups are under Delivery Work.', 'cetech-woocommerce-delivery-engine' ),
			],
		};

		AdminPageLayout::render_empty_state( $title, $text );
	}

	private function render_bulk_form( string $view, ?int $area ): void {
		echo '<form method="post" id="' . esc_attr( self::BULK_FORM_ID ) . '" class="cetech-de-day-bulk cetech-de-day-screen-only" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_BULK_STATUS ) . '" />';
		foreach ( self::url_args( $view, $area ) as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}
		AdminFormHelper::nonce_field( self::ACTION_BULK_STATUS );

		echo '<p><label for="cetech-de-day-status">' . esc_html__( 'Set the ticked deliveries to', 'cetech-woocommerce-delivery-engine' ) . '</label> ';
		echo '<select id="cetech-de-day-status" name="target_status" required><option value="">' . esc_html__( 'Choose a status', 'cetech-woocommerce-delivery-engine' ) . '</option>';
		foreach ( ShipmentBulkStatusService::targets() as $target ) {
			echo '<option value="' . esc_attr( $target->value ) . '">' . esc_html( $target->label() ) . '</option>';
		}
		echo '</select></p>';

		echo '<p><label for="cetech-de-day-reason">' . esc_html__( 'Reason, for staff only', 'cetech-woocommerce-delivery-engine' ) . '</label> ';
		echo '<input type="text" class="regular-text" id="cetech-de-day-reason" name="status_reason" aria-describedby="cetech-de-day-reason-help" />';
		echo '<br /><span class="description" id="cetech-de-day-reason-help">' . esc_html__( 'Needed for Delivery attempt failed, Returned to store and Delayed, and for a delivery that is Delayed now.', 'cetech-woocommerce-delivery-engine' ) . '</span></p>';

		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Change status', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';

		if ( $this->flags->is_enabled( 'enable_shipment_status_emails' ) ) {
			echo '<p class="description">' . esc_html__( 'Customers get an email straight away for Dispatched, Out for delivery, Delivered, Delivery attempt failed and Delayed, unless that email is switched off in WooCommerce.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		echo '</form>';
	}

	/**
	 * @param list<DayDeliveryRow>        $rows
	 * @param array<int, DeliveryJourney> $journeys
	 */
	private function render_group( string $group, array $rows, StaffReturn $back, array $journeys ): void {
		$title = match ( $group ) {
			DayDeliveriesQuery::GROUP_LATE => __( 'Late', 'cetech-woocommerce-delivery-engine' ),
			DayDeliveriesQuery::GROUP_TODAY => __( 'Today', 'cetech-woocommerce-delivery-engine' ),
			DayDeliveriesQuery::GROUP_NO_DAY => __( 'No fixed day', 'cetech-woocommerce-delivery-engine' ),
			DayDeliveriesQuery::GROUP_LATER => __( 'Later days', 'cetech-woocommerce-delivery-engine' ),
			default => __( 'Delivered today', 'cetech-woocommerce-delivery-engine' ),
		};
		$heading  = 'cetech-de-day-' . $group;
		$tickable = DayDeliveriesQuery::GROUP_DONE !== $group;

		echo '<section class="cetech-de-day-group" aria-labelledby="' . esc_attr( $heading ) . '">';
		echo '<h2 id="' . esc_attr( $heading ) . '">' . esc_html( $title ) . ' <span class="cetech-de-day-count">(' . esc_html( (string) count( $rows ) ) . ')</span></h2>';
		echo '<table class="widefat striped cetech-de-day-table"><thead><tr><td class="cetech-de-day-tick">';
		if ( $tickable ) {
			/* translators: %s: name of a group of deliveries, such as Late */
			echo '<input type="checkbox" data-cetech-de-tick-group aria-label="' . esc_attr( sprintf( __( 'Tick all: %s', 'cetech-woocommerce-delivery-engine' ), $title ) ) . '" />';
		}
		echo '</td>';
		foreach ( self::columns() as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$this->render_row( $row, $tickable, $back, $journeys[ $row->shipment->id ] ?? DeliveryJourney::of( $row->shipment ) );
		}
		echo '</tbody></table></section>';
	}

	/**
	 * @return list<string>
	 */
	private static function columns(): array {
		return [
			__( 'Delivery', 'cetech-woocommerce-delivery-engine' ),
			__( 'Area', 'cetech-woocommerce-delivery-engine' ),
			__( 'Address', 'cetech-woocommerce-delivery-engine' ),
			__( 'Phone', 'cetech-woocommerce-delivery-engine' ),
			__( 'Items', 'cetech-woocommerce-delivery-engine' ),
			__( 'When', 'cetech-woocommerce-delivery-engine' ),
			__( 'Status', 'cetech-woocommerce-delivery-engine' ),
		];
	}

	private function render_row( DayDeliveryRow $row, bool $tickable, StaffReturn $back, DeliveryJourney $journey ): void {
		$shipment  = $row->shipment;
		$reference = ShipmentPresentation::staff_reference( $shipment );
		$detail    = $back->shipment_url( $shipment->id );

		echo '<tr id="' . esc_attr( StaffReturn::row_id( $shipment->id ) ) . '"><td class="cetech-de-day-tick">';
		if ( $tickable ) {
			/* translators: %s: shipment reference */
			echo '<input type="checkbox" name="shipment_ids[]" form="' . esc_attr( self::BULK_FORM_ID ) . '" value="' . esc_attr( (string) $shipment->id ) . '" data-cetech-de-tick aria-label="' . esc_attr( sprintf( __( 'Tick delivery %s', 'cetech-woocommerce-delivery-engine' ), $reference ) ) . '" />';
		}
		echo '</td>';

		$cells = [
			'<a href="' . esc_url( $detail ) . '"><strong>' . esc_html( $reference ) . '</strong></a><br />' . esc_html( $row->customer_label ) . $this->unpaid_html( $row ),
			esc_html( $row->area_label ),
			ShipmentPresentation::address_html( $row->contact ) . $this->note_html( $row ),
			ShipmentPresentation::phone_html( $row->contact, $row->order_number ),
			$this->items_html( $row ),
			$this->when_html( $row ),
			'<span class="' . esc_attr( ShipmentPresentation::status_badge_class( $shipment->status ) ) . '">' . esc_html( StationDeliveryOptions::status_label( $shipment ) ) . '</span>' . ( $journey->is_finished() ? '' : '<br /><a class="cetech-de-day-screen-only" href="' . esc_url( $detail ) . '">' . esc_html( DeliveryTaskText::open_button( $journey ) ) . '<span class="screen-reader-text"> ' . esc_html( $reference ) . '</span></a>' ),
		];

		foreach ( self::columns() as $index => $label ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every cell is escaped where it is built.
			echo '<td data-label="' . esc_attr( $label ) . '"><div>' . $cells[ $index ] . '</div></td>';
		}
		echo '</tr>';
	}

	private function unpaid_html( DayDeliveryRow $row ): string {
		if ( null === $row->unpaid_amount ) {
			return '';
		}

		return '<br /><strong class="cetech-de-day-unpaid">' . esc_html(
			/* translators: %s: amount of money */
			sprintf( __( 'Not paid yet: %s for the whole order', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::amount( $row->unpaid_amount, $row->shipment->currency_code ) )
		) . '</strong>';
	}

	private function note_html( DayDeliveryRow $row ): string {
		if ( null === $row->contact || '' === $row->contact->customer_note ) {
			return null !== $row->contact && StationDeliveryOptions::serves( $row->shipment )
				? '<br /><em>' . esc_html__( 'The customer did not write which station.', 'cetech-woocommerce-delivery-engine' ) . '</em>'
				: '';
		}

		/* translators: %s: what the customer wrote at checkout */
		return '<br /><em>' . esc_html( sprintf( __( 'Customer: %s', 'cetech-woocommerce-delivery-engine' ), $row->contact->customer_note ) ) . '</em>';
	}

	private function items_html( DayDeliveryRow $row ): string {
		$lines = [];

		foreach ( $row->items as $item ) {
			$name    = trim( $item->product_name_snapshot );
			$lines[] = esc_html( $item->quantity . ' × ' . ( '' !== $name ? $name : __( 'Item unavailable', 'cetech-woocommerce-delivery-engine' ) ) );
		}

		return [] === $lines ? '—' : implode( '<br />', $lines );
	}

	private function when_html( DayDeliveryRow $row ): string {
		if ( ShipmentStatus::Delivered === $row->shipment->status ) {
			$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $row->shipment->delivered_at, new \DateTimeZone( 'UTC' ) );

			return false === $time ? '—' : esc_html( $time->setTimezone( $this->query->now()->getTimezone() )->format( 'H:i' ) );
		}

		$html = esc_html( ShipmentPresentation::list_eta_label( $row->shipment ) );

		if ( '' === $row->promised_to && '' !== $row->ordered_on ) {
			/* translators: %s: date of the order */
			$html .= '<br /><span class="description">' . esc_html( sprintf( __( 'Ordered %s', 'cetech-woocommerce-delivery-engine' ), $this->date_label( $row->ordered_on, 'j M' ) ) ) . '</span>';
		}

		return $html;
	}

	private function date_label( string $date, string $format ): string {
		$noon = new \DateTimeImmutable( $date . ' 12:00:00', new \DateTimeZone( 'UTC' ) );

		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $noon->getTimestamp(), new \DateTimeZone( 'UTC' ) ) : $noon->format( $format );
	}

	/**
	 * @return array<string, string>
	 */
	private static function url_args( string $view, ?int $area_id ): array {
		$args = DayDeliveriesQuery::VIEW_TODAY === $view ? [] : [ 'view' => $view ];

		return null === $area_id ? $args : $args + [ 'area' => (string) $area_id ];
	}

	/**
	 * @param array<mixed> $request
	 */
	private static function view_from( array $request ): string {
		$view = isset( $request['view'] ) && is_string( $request['view'] ) ? sanitize_key( wp_unslash( $request['view'] ) ) : '';

		return in_array( $view, DayDeliveriesQuery::views(), true ) ? $view : DayDeliveriesQuery::VIEW_TODAY;
	}

	/**
	 * @param array<mixed> $request
	 */
	private static function area_from( array $request ): ?int {
		$area = $request['area'] ?? '';

		return is_string( $area ) && ctype_digit( $area ) ? (int) $area : null;
	}
}
