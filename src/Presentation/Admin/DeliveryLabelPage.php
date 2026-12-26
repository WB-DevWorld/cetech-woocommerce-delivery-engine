<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Shipment\ContactNumber;
use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Application\Shipment\DeliveryLabel;
use CetechDeliveryEngine\Application\Shipment\DeliveryLabelQuery;
use CetechDeliveryEngine\Application\Shipment\DeliveryLabels;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Support\QrCode;

/**
 * Labels that staff print and stick on a parcel. A page of its own, without the WordPress menus.
 *
 * Shows customer names, addresses and phone numbers, so it needs the same permission as Shipments
 * and is never kept by a browser or cache. Nothing is written: it only reads.
 */
final class DeliveryLabelPage {

	public const ACTION = 'cetech_de_delivery_labels';

	public const CAPABILITY = 'manage_shipments';

	public const PAPER_SHEET = 'a4';
	public const PAPER_LABEL = '100x150';

	/** Remembers the paper on this computer, because the printer belongs to the computer. Set by the page's script. */
	public const PAPER_COOKIE = 'cetech_de_label_paper';

	private const PER_SHEET = 4;

	private const MAX_PARCELS = 20;

	/** A long address leaves less room. What does not fit is counted, never cut off unseen. */
	private const LISTED_ITEMS      = 5;
	private const LISTED_ITEMS_LONG = 2;

	private const NOTE_LENGTH      = 160;
	private const NOTE_LENGTH_LONG = 60;

	public function __construct(
		private readonly DeliveryLabelQuery $query,
		private readonly ContactNumber $contact_number
	) {
	}

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, [ $this, 'render' ] );
		add_action( ShipmentsPage::DETAIL_PANELS_ACTION, [ $this, 'render_shipment_panel' ], 5, 2 );
		add_action( ShipmentGuide::TASK_TOOLS_ACTION, [ $this, 'render_task_tool' ], 5, 2 );
	}

	/**
	 * @param list<int> $shipment_ids
	 */
	public static function url( array $shipment_ids ): string {
		return add_query_arg( [ 'action' => self::ACTION, 'shipments' => implode( ',', $shipment_ids ) ], admin_url( 'admin-post.php' ) );
	}

	/**
	 * A button that opens the labels of a whole list, or of its ticked rows, in a new tab.
	 *
	 * @param list<int> $shipment_ids Every shipment of the list. The script narrows it to the ticked ones.
	 */
	public static function render_list_button( array $shipment_ids, string $help = '' ): void {
		if ( [] === $shipment_ids ) {
			return;
		}

		echo '<form method="get" target="_blank" class="cetech-de-day-screen-only" data-cetech-de-labels action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="shipments" value="' . esc_attr( implode( ',', $shipment_ids ) ) . '" />';
		echo '<button type="submit" class="button">' . esc_html__( 'Print labels', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		if ( '' !== $help ) {
			echo ' <span class="description">' . esc_html( $help ) . '</span>';
		}
		echo '</p></form>';
	}

	/** The label goes on the parcel while it is packed, so the open task shows it there. */
	private static function belongs_to_task( ?DeliveryJourney $journey ): bool {
		return null !== $journey && ! $journey->is_finished() && in_array( $journey->step, [ DeliveryJourney::PACK, DeliveryJourney::PREPARE, DeliveryJourney::SEND ], true );
	}

	public function render_task_tool( Shipment $shipment, ?DeliveryJourney $journey = null ): void {
		if ( self::belongs_to_task( $journey ) ) {
			$this->render_label_link( $shipment );
		}
	}

	/** At any other step the same link is under the task. */
	public function render_shipment_panel( Shipment $shipment, ?DeliveryJourney $journey = null ): void {
		if ( ! self::belongs_to_task( $journey ) ) {
			$this->render_label_link( $shipment );
		}
	}

	private function render_label_link( Shipment $shipment ): void {
		AdminPageLayout::open_section( __( 'Parcel label', 'cetech-woocommerce-delivery-engine' ) );
		echo '<p><a class="button" target="_blank" href="' . esc_url( self::url( [ $shipment->id ] ) ) . '">' . esc_html__( 'Print label', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'Opens a page with the label. There you choose the paper and the number of parcels.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		AdminPageLayout::close_section();
	}

	public function render(): void {
		AdminPageAccess::require_capability( self::CAPABILITY );

		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=UTF-8' );
			header( 'Cache-Control: no-store, private' );
			header( 'Referrer-Policy: same-origin' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only chooses what to show.
		$request = wp_unslash( $_GET );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$ids     = array_values( array_unique( array_filter( array_map( 'absint', explode( ',', self::text( $request, 'shipments' ) ) ) ) ) );
		$result  = $this->query->for_shipments( $ids );
		$cookie  = isset( $_COOKIE[ self::PAPER_COOKIE ] ) && is_string( $_COOKIE[ self::PAPER_COOKIE ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::PAPER_COOKIE ] ) ) : '';
		$paper   = '' !== self::text( $request, 'paper' ) ? self::text( $request, 'paper' ) : $cookie;
		$paper   = self::PAPER_LABEL === $paper ? self::PAPER_LABEL : self::PAPER_SHEET;
		$parcels = 1 === count( $result->labels ) ? min( self::MAX_PARCELS, max( 1, absint( self::text( $request, 'parcels' ) ) ) ) : 1;
		$inside  = '1' === self::text( $request, 'inside' );
		$note    = '1' === self::text( $request, 'note' );

		echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="UTF-8" /><meta name="viewport" content="width=device-width, initial-scale=1" />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress builds these attributes.
		echo '<title>' . esc_html__( 'Parcel labels', 'cetech-woocommerce-delivery-engine' ) . '</title>';
		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- a page of its own, without WordPress's header.
		echo '<link rel="stylesheet" href="' . esc_url( CETECH_DE_URL . 'assets/admin/delivery-labels.css?ver=' . CETECH_DE_VERSION ) . '" />';
		echo '<style>@page{size:' . ( self::PAPER_LABEL === $paper ? '100mm 150mm' : 'A4 portrait' ) . ';margin:0}</style>';
		echo '</head><body class="paper-' . esc_attr( $paper ) . '">';

		$this->render_controls( $ids, $result, $paper, $parcels, $inside, $note );
		$this->render_labels( $result->labels, $paper, $parcels, $inside, $note );

		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- as above.
		echo '<script src="' . esc_url( CETECH_DE_URL . 'assets/admin/delivery-labels.js?ver=' . CETECH_DE_VERSION ) . '"></script></body></html>';
	}

	/**
	 * @param list<int> $ids
	 */
	private function render_controls( array $ids, DeliveryLabels $result, string $paper, int $parcels, bool $inside, bool $note ): void {
		$count = count( $result->labels );

		echo '<header class="controls"><h1>' . esc_html__( 'Parcel labels', 'cetech-woocommerce-delivery-engine' ) . '</h1>';

		if ( count( $ids ) > DeliveryLabelQuery::LIMIT ) {
			/* translators: %d: number of deliveries */
			echo '<p class="warning">' . esc_html( sprintf( __( 'Only the first %d are here. Print the rest separately.', 'cetech-woocommerce-delivery-engine' ), DeliveryLabelQuery::LIMIT ) ) . '</p>';
		}

		if ( [] !== $result->refused ) {
			echo '<p class="warning">' . esc_html(
				sprintf(
					/* translators: %s: shipment references, separated by commas */
					__( 'No label for %s: the shipment or its order was cancelled, refunded or removed.', 'cetech-woocommerce-delivery-engine' ),
					implode( ', ', array_map( [ ShipmentPresentation::class, 'staff_reference' ], $result->refused ) )
				)
			) . '</p>';
		}

		// Shown by the script when a label had to leave something out.
		echo '<p class="warning" data-cut hidden>' . esc_html__( 'Not everything fits on every label. Leave out the customer’s note or what is inside.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		if ( 0 === $count ) {
			echo '<p>' . esc_html__( 'There is nothing to print.', 'cetech-woocommerce-delivery-engine' ) . '</p></header>';
			return;
		}

		echo '<form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="shipments" value="' . esc_attr( implode( ',', $ids ) ) . '" />';
		echo '<label>' . esc_html__( 'Paper', 'cetech-woocommerce-delivery-engine' ) . ' <select name="paper" data-cookie="' . esc_attr( self::PAPER_COOKIE ) . '">';
		foreach ( [
			self::PAPER_SHEET => __( 'A4, four labels on a sheet', 'cetech-woocommerce-delivery-engine' ),
			self::PAPER_LABEL => __( 'Label printer, 100 × 150 mm', 'cetech-woocommerce-delivery-engine' ),
		] as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $paper, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label> ';
		if ( 1 === $count ) {
			echo '<label>' . esc_html__( 'Number of parcels', 'cetech-woocommerce-delivery-engine' ) . ' <input type="number" name="parcels" min="1" max="' . esc_attr( (string) self::MAX_PARCELS ) . '" value="' . esc_attr( (string) $parcels ) . '" /></label> ';
		}
		echo '<label><input type="checkbox" name="inside" value="1"' . checked( $inside, true, false ) . ' /> ' . esc_html__( 'Print what is inside', 'cetech-woocommerce-delivery-engine' ) . '</label> ';
		echo '<label><input type="checkbox" name="note" value="1"' . checked( $note, true, false ) . ' /> ' . esc_html__( 'Print the customer’s note', 'cetech-woocommerce-delivery-engine' ) . '</label> ';
		echo '<button type="submit">' . esc_html__( 'Update', 'cetech-woocommerce-delivery-engine' ) . '</button> ';
		echo '<button type="button" class="primary" data-print>' . esc_html__( 'Print', 'cetech-woocommerce-delivery-engine' ) . '</button></form>';
		echo '<p>' . esc_html__( 'In the print window, choose the same paper, 100% size and no margins. A label shows a customer’s name, address and phone number: destroy the ones you don’t use.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '</header>';
	}

	/**
	 * @param list<DeliveryLabel> $labels
	 */
	private function render_labels( array $labels, string $paper, int $parcels, bool $inside, bool $note ): void {
		$html = [];
		foreach ( $labels as $label ) {
			for ( $parcel = 1; $parcel <= $parcels; ++$parcel ) {
				$html[] = $this->label_html( $label, $parcel, $parcels, $inside, $note );
			}
		}

		echo '<main>';
		foreach ( array_chunk( $html, self::PAPER_LABEL === $paper ? 1 : self::PER_SHEET ) as $sheet ) {
			echo '<div class="sheet">' . implode( '', $sheet ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in label_html().
		}
		echo '</main>';
	}

	private function label_html( DeliveryLabel $label, int $parcel, int $parcels, bool $inside, bool $note ): string {
		$shipment  = $label->shipment;
		$recipient = $label->recipient_lines();
		$name      = array_shift( $recipient );
		$length    = mb_strlen( $name . implode( '', $recipient ) ) + 25 * count( $recipient );
		$class     = $length > 330 ? ' is-very-long' : ( $length > 210 ? ' is-long' : '' );

		$html  = '<article class="label' . $class . '">';
		$html .= '<div class="from">' . implode( '<br />', array_map( 'esc_html', $this->sender_lines() ) ) . '</div>';
		$html .= '<div class="service">' . esc_html( ShipmentPresentation::delivery_option_label( $shipment ) ) . '</div>';

		$html .= '<div class="to"><span class="caption">' . esc_html( $shipment->isPickup() ? __( 'Customer', 'cetech-woocommerce-delivery-engine' ) : __( 'Deliver to', 'cetech-woocommerce-delivery-engine' ) ) . '</span>';
		$html .= '<strong class="name">' . esc_html( $name ) . '</strong>';
		$html .= '<span class="address">' . implode( '<br />', array_map( 'esc_html', $recipient ) ) . '</span>';
		$html .= '<span class="phone">' . ( '' === $label->contact->phone
			? esc_html__( 'No phone number on the order', 'cetech-woocommerce-delivery-engine' )
			/* translators: %s: phone number */
			: esc_html( sprintf( __( 'Phone: %s', 'cetech-woocommerce-delivery-engine' ), $label->contact->phone ) ) ) . '</span></div>';

		if ( null !== $label->unpaid_amount ) {
			/* translators: %s: amount of money */
			$html .= '<div class="unpaid">' . esc_html( sprintf( __( 'Not paid yet: %s for the whole order', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::amount( $label->unpaid_amount, $shipment->currency_code ) ) ) . '</div>';
		}

		$html   .= '<div class="more">';
		$carrier = trim( $shipment->tracking_carrier_display . ' ' . $shipment->tracking_number );
		if ( ! $shipment->isPickup() && '' !== $carrier ) {
			/* translators: %s: carrier name and tracking number */
			$html .= '<p>' . esc_html( sprintf( __( 'Carrier: %s', 'cetech-woocommerce-delivery-engine' ), $carrier ) ) . '</p>';
		}
		if ( $note && '' !== $label->contact->customer_note ) {
			/* translators: %s: what the customer wrote at checkout */
			$html .= '<p>' . esc_html( sprintf( __( 'Customer: %s', 'cetech-woocommerce-delivery-engine' ), self::shorten( $label->contact->customer_note, '' === $class ? self::NOTE_LENGTH : self::NOTE_LENGTH_LONG ) ) ) . '</p>';
		}
		if ( $inside ) {
			$html .= $this->items_html( $label, '' === $class ? self::LISTED_ITEMS : self::LISTED_ITEMS_LONG );
		}
		$html .= '</div>';

		$order = $label->order_number;
		$html .= '<div class="foot"><div class="reference">';
		$html .= '<span class="caption">' . esc_html__( 'Order', 'cetech-woocommerce-delivery-engine' ) . '</span><strong class="order' . ( mb_strlen( $order ) > 9 ? ' is-long' : '' ) . '">' . esc_html( $order ) . '</strong>';
		$html .= '<span>' . esc_html( ShipmentPresentation::staff_reference( $shipment ) ) . '</span>';
		if ( $parcels > 1 ) {
			/* translators: 1: number of this parcel, 2: how many parcels there are */
			$html .= '<strong class="parcel">' . esc_html( sprintf( __( 'Parcel %1$d of %2$d', 'cetech-woocommerce-delivery-engine' ), $parcel, $parcels ) ) . '</strong>';
		}
		/* translators: %s: date */
		$html .= '<span class="printed">' . esc_html( sprintf( __( 'Printed %s', 'cetech-woocommerce-delivery-engine' ), wp_date( 'j M Y' ) ) ) . '</span></div>';
		// The code holds only the address of the staff page, which asks for a login. Nothing about the customer.
		$html .= '<div class="code">' . QrCode::svg( add_query_arg( [ 'page' => ShipmentsPage::SLUG, 'shipment' => (string) $shipment->id ], admin_url( 'admin.php' ) ) ) . '<span>' . esc_html__( 'For shop staff', 'cetech-woocommerce-delivery-engine' ) . '</span></div></div>';

		return $html . '</article>';
	}

	private function items_html( DeliveryLabel $label, int $limit ): string {
		$lines = [];
		foreach ( array_slice( $label->items, 0, $limit ) as $item ) {
			$name    = trim( $item->product_name_snapshot );
			$lines[] = esc_html( $item->quantity . ' × ' . self::shorten( '' !== $name ? $name : __( 'Item unavailable', 'cetech-woocommerce-delivery-engine' ), 45 ) );
		}
		$more = count( $label->items ) - count( $lines );
		if ( $more > 0 ) {
			/* translators: %d: number of products */
			$lines[] = esc_html( sprintf( __( 'And %d more.', 'cetech-woocommerce-delivery-engine' ), $more ) );
		}

		return [] === $lines ? '' : '<p>' . implode( '<br />', $lines ) . '</p>';
	}

	/**
	 * The shop, so a lost parcel can come back.
	 *
	 * @return list<string>
	 */
	private function sender_lines(): array {
		$name  = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		$place = array_filter( array_map( static fn ( string $option ): string => trim( (string) get_option( $option, '' ) ), [ 'woocommerce_store_address', 'woocommerce_store_address_2', 'woocommerce_store_city' ] ) );

		return array_values( array_filter( [ $name, implode( ', ', $place ), $this->contact_number->get() ] ) );
	}

	private static function shorten( string $text, int $length ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );

		return mb_strlen( $text ) > $length ? rtrim( mb_substr( $text, 0, $length - 1 ) ) . '…' : $text;
	}

	/**
	 * @param array<mixed> $request
	 */
	private static function text( array $request, string $key ): string {
		return isset( $request[ $key ] ) && is_string( $request[ $key ] ) ? sanitize_text_field( $request[ $key ] ) : '';
	}
}
