<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\FeeAfterOrder;

use CetechDeliveryEngine\Application\Destination\WooCommerceCountryCatalog;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderService;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderSettings;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\DeliveryRoute;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\FeeAfterOrder\DeclineRule;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangementRefused as Refused;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeStatus;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminFormHelper;
use CetechDeliveryEngine\Presentation\Admin\AdminMenu;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\AdminPageRenderer;
use CetechDeliveryEngine\Presentation\Admin\SetupWizardPage;
use CetechDeliveryEngine\Presentation\Frontend\FeeAfterOrder\FeeAnswerPanel;
use WC_Order;

/** Delivery Engine → Delivery Fees: orders that wait for a fee or an answer, one order in detail, and the settings. */
final class DeliveryFeesPage {

	public const SLUG = 'cetech-delivery-engine-delivery-fees';

	public const CAPABILITY = 'manage_shipments';

	public const SETTINGS_CAPABILITY = 'manage_delivery_rate_cards';

	private const ACTION_OFFER    = 'cetech_de_fee_offer';
	private const ACTION_ANSWER   = 'cetech_de_fee_record_answer';
	private const ACTION_SETTINGS = 'cetech_de_fee_settings';

	private const LIST_LIMIT = 50;

	/**
	 * Everything is made only when it is used, because this page is known on every admin screen.
	 *
	 * @param \Closure(): FeeAfterOrderService             $service
	 * @param \Closure(): DeliveryOfferRepositoryInterface $offers
	 * @param \Closure(): AdminActionHandler               $handler
	 * @param \Closure(): bool                             $is_on
	 */
	public function __construct(
		private readonly \Closure $service,
		private readonly \Closure $offers,
		private readonly \Closure $handler,
		private readonly \Closure $is_on
	) {
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_menu' ], 20 );
		add_action( 'admin_init', [ $this, 'handle_actions' ] );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', [ $this, 'render_order_box' ], 15, 1 );
	}

	public static function order_url( int $order_id ): string {
		return add_query_arg( 'order_id', $order_id, AdminPageRenderer::list_url( self::SLUG ) );
	}

	/** Off the menu while the switch is off. Its address keeps working, for orders that are still open. */
	public function add_menu(): void {
		if ( AdminPageAccess::current_user_is_restricted() ) {
			return;
		}

		$parent     = isset( $GLOBALS['admin_page_hooks'][ AdminMenu::PARENT_SLUG ] ) ? AdminMenu::PARENT_SLUG : SetupWizardPage::SLUG;
		$title      = __( 'Delivery Fees', 'cetech-woocommerce-delivery-engine' );
		$capability = current_user_can( self::CAPABILITY ) ? self::CAPABILITY : self::SETTINGS_CAPABILITY;
		add_submenu_page( ( $this->is_on )() ? $parent : '', $title, $title, $capability, self::SLUG, [ $this, 'render' ] );
	}

	public function handle_actions(): void {
		if ( ! isset( $_POST['cetech_de_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- each action is checked below.
			return;
		}

		if ( ( $this->handler )()->verify_post( self::ACTION_OFFER, self::ACTION_OFFER, self::CAPABILITY, self::SLUG ) ) {
			$this->save_offer();
		}

		if ( ( $this->handler )()->verify_post( self::ACTION_ANSWER, self::ACTION_ANSWER, self::CAPABILITY, self::SLUG ) ) {
			$this->save_answer();
		}

		if ( ( $this->handler )()->verify_post( self::ACTION_SETTINGS, self::ACTION_SETTINGS, self::SETTINGS_CAPABILITY, self::SLUG ) ) {
			$this->save_settings();
		}
	}

	private function save_offer(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in handle_actions().
		$order_id = absint( $_POST['order_id'] ?? 0 );
		$raw      = str_replace( [ ' ', "\u{00A0}" ], '', sanitize_text_field( wp_unslash( (string) ( $_POST['amount'] ?? '' ) ) ) );
		$note     = sanitize_textarea_field( wp_unslash( (string) ( $_POST['note'] ?? '' ) ) );
		$days     = min( FeeAfterOrderSettings::MAX_VALID_DAYS, absint( $_POST['valid_days'] ?? FeeAfterOrderSettings::DEFAULT_VALID_DAYS ) );
		// phpcs:enable
		$decimal = wc_get_price_decimal_separator();
		// Only the shop's own decimal sign, or a point. Anything else could be read as another amount.
		$amount = 1 === preg_match( '/\A[0-9]{1,10}(?:(?:\.|' . preg_quote( $decimal, '/' ) . ')[0-9]{1,' . max( 1, wc_get_price_decimals() ) . '})?\z/', $raw ) ? (string) wc_format_decimal( str_replace( $decimal, '.', $raw ) ) : '';

		try {
			( $this->service )()->offer( $order_id, $amount, mb_substr( $note, 0, 500 ), $days, $this->me() );
			( $this->handler )()->notices()->flash_success( __( 'The delivery fee was sent to the customer.', 'cetech-woocommerce-delivery-engine' ) );
		} catch ( Refused $refused ) {
			( $this->handler )()->notices()->flash_error( FeeStatusText::refusal( $refused->reason ) );
		}

		( $this->handler )()->redirect( self::SLUG, [ 'order_id' => (string) $order_id ] );
	}

	/** Many customers answer by phone or WhatsApp. Staff record it, and the history says that they did. */
	private function save_answer(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in handle_actions().
		$order_id = absint( $_POST['order_id'] ?? 0 );
		$answer   = sanitize_key( wp_unslash( (string) ( $_POST['answer'] ?? '' ) ) );
		$offer    = absint( $_POST['offer_number'] ?? 0 );
		$pickup   = absint( $_POST['pickup_location_id'] ?? 0 );
		// phpcs:enable
		try {
			match ( $answer ) {
				'accept'  => ( $this->service )()->accept( $order_id, $offer, $this->me() ),
				'collect' => ( $this->service )()->collect( $order_id, $pickup, $this->me() ),
				'decline' => ( $this->service )()->decline( $order_id, $this->me() ),
				default   => throw new Refused( Refused::FAILED ),
			};
			( $this->handler )()->notices()->flash_success( __( 'The answer was saved.', 'cetech-woocommerce-delivery-engine' ) );
		} catch ( Refused $refused ) {
			( $this->handler )()->notices()->flash_error( FeeStatusText::refusal( $refused->reason ) );
		}

		( $this->handler )()->redirect( self::SLUG, [ 'order_id' => (string) $order_id ] );
	}

	private function save_settings(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- checked in handle_actions(); from_input() keeps only known values.
		$input = wp_unslash( $_POST );
		FeeAfterOrderSettings::from_input( $input )->save();
		if ( class_exists( '\WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::get_transient_version( 'shipping', true ); // Carts must not keep an answer from before.
		}
		( $this->handler )()->notices()->flash_success( __( 'The settings were saved.', 'cetech-woocommerce-delivery-engine' ) );
		( $this->handler )()->redirect( self::SLUG );
	}

	private function me(): string {
		return 'user:' . get_current_user_id();
	}

	public function render(): void {
		AdminPageAccess::require_any_capability( self::CAPABILITY, self::SETTINGS_CAPABILITY );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses what to show.
		$order_id = absint( $_GET['order_id'] ?? 0 );
		$order    = $order_id > 0 && current_user_can( self::CAPABILITY ) ? wc_get_order( $order_id ) : null;

		AdminPageLayout::open_page();
		AdminPageLayout::render_page_header(
			__( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ),
			/* translators: %s: order number */
			$order instanceof WC_Order ? sprintf( __( 'Delivery fee for order %s', 'cetech-woocommerce-delivery-engine' ), $order->get_order_number() ) : __( 'Delivery Fees', 'cetech-woocommerce-delivery-engine' ),
			__( 'Some places have no delivery price yet. Customers there order first, you send them a fee, and they accept it or collect.', 'cetech-woocommerce-delivery-engine' ),
			$order instanceof WC_Order ? [ 'label' => __( 'All delivery fees', 'cetech-woocommerce-delivery-engine' ), 'url' => AdminPageRenderer::list_url( self::SLUG ) ] : null
		);
		( $this->handler )()->notices()->render_notices();

		if ( $order instanceof WC_Order ) {
			$this->render_order( $order );
		} else {
			if ( ! ( $this->is_on )() ) {
				AdminPageLayout::render_info_notice( __( 'This is switched off, so no new order can be placed without a delivery price. Turn it on under Delivery Engine → Settings. Orders already placed can still be finished here.', 'cetech-woocommerce-delivery-engine' ) );
			}
			if ( current_user_can( self::CAPABILITY ) ) {
				$this->render_lists();
			}
			if ( current_user_can( self::SETTINGS_CAPABILITY ) ) {
				$this->render_settings();
			}
		}

		AdminPageLayout::close_page();
	}

	private function render_lists(): void {
		foreach ( [
			[ FeeStatus::WaitingForOffer, __( 'Waiting for a fee from you', 'cetech-woocommerce-delivery-engine' ), __( 'Oldest first. Work out the cost of the delivery and send it.', 'cetech-woocommerce-delivery-engine' ) ],
			[ FeeStatus::Declined, __( 'The customer wants neither', 'cetech-woocommerce-delivery-engine' ), __( 'Contact the customer. Cancel or refund the order in WooCommerce if you agree on that: nothing happens by itself.', 'cetech-woocommerce-delivery-engine' ) ],
			[ FeeStatus::Offered, __( 'Waiting for the customer', 'cetech-woocommerce-delivery-engine' ), null ],
			[ FeeStatus::Accepted, __( 'Accepted, not paid yet', 'cetech-woocommerce-delivery-engine' ), null ],
		] as [ $status, $title, $description ] ) {
			$orders = $this->orders( $status );

			if ( [] === $orders && FeeStatus::WaitingForOffer !== $status ) {
				continue;
			}

			AdminPageLayout::open_section( $title, $description );
			$rows = [];
			foreach ( $orders as $order ) {
				$arrangement = FeeArrangementStore::read( $order );
				if ( null === $arrangement ) {
					continue;
				}
				$rows[] = [
					$order->get_order_number(),
					trim( $order->get_formatted_billing_full_name() ),
					self::place( $order ),
					wc_format_datetime( $order->get_date_created() ),
					null === $arrangement->amount ? '—' : FeeAfterOrderService::price( $order, $arrangement->amount ),
					FeeStatusText::label( $arrangement ),
					self::order_url( $order->get_id() ),
				];
			}
			$this->render_rows( $rows );
			if ( count( $orders ) === self::LIST_LIMIT ) {
				/* translators: %d: number of orders */
				echo '<p>' . esc_html( sprintf( __( 'Only the first %d orders are shown. More appear as you finish these.', 'cetech-woocommerce-delivery-engine' ), self::LIST_LIMIT ) ) . '</p>';
			}
			AdminPageLayout::close_section();
		}
	}

	/** @param list<list<string>> $rows The last cell is the address of the order's page. */
	private function render_rows( array $rows ): void {
		if ( [] === $rows ) {
			echo '<p>' . esc_html__( 'No order is waiting.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

			return;
		}

		echo '<div class="cetech-de-admin-table-wrap" style="overflow-x:auto"><table class="widefat striped cetech-de-admin-table" style="min-width:640px"><thead><tr>';
		foreach ( [ __( 'Order', 'cetech-woocommerce-delivery-engine' ), __( 'Customer', 'cetech-woocommerce-delivery-engine' ), __( 'Deliver to', 'cetech-woocommerce-delivery-engine' ), __( 'Ordered', 'cetech-woocommerce-delivery-engine' ), __( 'Fee', 'cetech-woocommerce-delivery-engine' ), __( 'State', 'cetech-woocommerce-delivery-engine' ) ] as $header ) {
			echo '<th scope="col">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$url = (string) array_pop( $row );
			echo '<tr><td><a href="' . esc_url( $url ) . '"><strong>' . esc_html( (string) array_shift( $row ) ) . '</strong></a></td>';
			foreach ( $row as $cell ) {
				echo '<td>' . esc_html( $cell ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/** @return list<WC_Order> Only orders whose products are bought, oldest first. */
	private function orders( FeeStatus $status ): array {
		$statuses = array_map( static fn ( string $key ): string => str_starts_with( $key, 'wc-' ) ? substr( $key, 3 ) : $key, array_keys( wc_get_order_statuses() ) );
		$orders   = wc_get_orders(
			[
				'type'       => 'shop_order',
				'status'     => array_values( array_diff( $statuses, FeeAfterOrderService::NO_OFFER_STATUSES ) ),
				'limit'      => self::LIST_LIMIT,
				'orderby'    => 'date',
				'order'      => 'ASC',
				'meta_key'   => FeeArrangementStore::META_STATUS, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $status->value, // phpcs:ignore WordPress.DB.SlowDBQuery
			]
		);

		return array_values( array_filter( is_array( $orders ) ? $orders : [], static fn ( mixed $order ): bool => $order instanceof WC_Order ) );
	}

	private static function place( WC_Order $order ): string {
		$country = $order->get_shipping_country();
		$state   = $order->get_shipping_state();
		$states  = '' !== $country ? WC()->countries->get_states( $country ) : [];

		return implode( ', ', array_filter( [ $order->get_shipping_city(), (string) ( is_array( $states ) ? $states[ $state ] ?? $state : $state ), $country ] ) );
	}

	private function render_order( WC_Order $order ): void {
		$arrangement = FeeArrangementStore::read( $order );

		if ( null === $arrangement ) {
			AdminPageLayout::render_info_notice( FeeStatusText::refusal( Refused::NOT_FOUND ) );

			return;
		}

		AdminPageLayout::open_section( FeeStatusText::label( $arrangement ) );
		$this->render_facts( $order, $arrangement );
		AdminPageLayout::close_section();

		if ( FeeStatus::Declined === $arrangement->status ) {
			AdminPageLayout::render_info_notice(
				match ( FeeAfterOrderSettings::load()->decline_rule ) {
					DeclineRule::FullRefund => __( 'You promise customers in this case that you cancel the order and give back everything they paid. Do that in WooCommerce: nothing happens by itself.', 'cetech-woocommerce-delivery-engine' ),
					default                 => __( 'Contact the customer and agree what happens. Cancel or refund the order in WooCommerce if needed: nothing happens by itself.', 'cetech-woocommerce-delivery-engine' ),
				}
			);
		}

		if ( ! $order->has_status( FeeAfterOrderService::NO_OFFER_STATUSES ) ) {
			if ( in_array( $arrangement->status, [ FeeStatus::WaitingForOffer, FeeStatus::Offered, FeeStatus::Declined, FeeStatus::Closed ], true ) ) {
				$this->render_offer_form( $order, $arrangement );
			}
			if ( in_array( $arrangement->status, [ FeeStatus::WaitingForOffer, FeeStatus::Offered, FeeStatus::Accepted, FeeStatus::Declined ], true ) ) {
				$this->render_answer_form( $order, $arrangement );
			}
		} else {
			AdminPageLayout::render_info_notice( __( 'A fee can be sent once the products of this order are paid, or the order is on hold or processing.', 'cetech-woocommerce-delivery-engine' ) );
		}

		AdminPageLayout::open_section( __( 'What happened', 'cetech-woocommerce-delivery-engine' ) );
		$rows = [];
		foreach ( array_reverse( $arrangement->history ) as $entry ) {
			$rows[] = [ FeeAnswerPanel::moment( $entry['at'] ), FeeStatusText::event( $entry['event'] ), null === $entry['amount'] ? '—' : FeeAfterOrderService::price( $order, $entry['amount'] ), FeeStatusText::by( $entry['by'] ) ];
		}
		AdminPageRenderer::render_table( [ __( 'When', 'cetech-woocommerce-delivery-engine' ), __( 'Step', 'cetech-woocommerce-delivery-engine' ), __( 'Fee', 'cetech-woocommerce-delivery-engine' ), __( 'Who', 'cetech-woocommerce-delivery-engine' ) ], $rows, true );
		AdminPageLayout::close_section();
	}

	private function render_facts( WC_Order $order, FeeArrangement $arrangement ): void {
		$items = [];
		foreach ( $order->get_items() as $item ) {
			$items[] = $item->get_name() . ' × ' . $item->get_quantity();
		}
		$facts = [
			__( 'Customer', 'cetech-woocommerce-delivery-engine' )        => implode( ', ', array_filter( [ trim( $order->get_formatted_billing_full_name() ), $order->get_shipping_phone() ?: $order->get_billing_phone(), $order->get_billing_email() ] ) ),
			__( 'Deliver to', 'cetech-woocommerce-delivery-engine' )      => str_replace( '<br/>', ', ', (string) $order->get_formatted_shipping_address() ),
			__( 'Products', 'cetech-woocommerce-delivery-engine' )        => implode( ', ', $items ),
			__( 'Order total', 'cetech-woocommerce-delivery-engine' )     => FeeAfterOrderService::price( $order, (string) $order->get_total() ) . ' (' . wc_get_order_status_name( $order->get_status() ) . ')',
			__( 'Delivery fee', 'cetech-woocommerce-delivery-engine' )    => null === $arrangement->amount || FeeStatus::Collecting === $arrangement->status ? '' : FeeAfterOrderService::price( $order, $arrangement->amount ),
			__( 'Note to the customer', 'cetech-woocommerce-delivery-engine' ) => $arrangement->note,
			__( 'Can be accepted until', 'cetech-woocommerce-delivery-engine' ) => FeeStatus::Offered === $arrangement->status && null !== $arrangement->valid_until ? FeeAnswerPanel::moment( $arrangement->valid_until ) : '',
			__( 'Collected at', 'cetech-woocommerce-delivery-engine' )    => (string) ( $arrangement->pickup['name'] ?? '' ),
		];
		echo '<table class="form-table" role="presentation">';
		foreach ( $facts as $label => $value ) {
			if ( '' !== trim( $value ) ) {
				echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( wp_strip_all_tags( $value ) ) ) . '</td></tr>';
			}
		}
		echo '</table><p><a class="button" href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open the order', 'cetech-woocommerce-delivery-engine' ) . '</a> ';
		$fee_order = $arrangement->fee_order_id > 0 ? wc_get_order( $arrangement->fee_order_id ) : null;
		if ( $fee_order instanceof WC_Order ) {
			/* translators: 1: order number, 2: order status */
			echo '<a class="button" href="' . esc_url( $fee_order->get_edit_order_url() ) . '">' . esc_html( sprintf( __( 'Open delivery fee order %1$s (%2$s)', 'cetech-woocommerce-delivery-engine' ), $fee_order->get_order_number(), wc_get_order_status_name( $fee_order->get_status() ) ) ) . '</a>';
		}
		echo '</p>';
	}

	private function render_offer_form( WC_Order $order, FeeArrangement $arrangement ): void {
		$first = null === $arrangement->amount;
		AdminPageLayout::open_section( $first ? __( 'Send the delivery fee', 'cetech-woocommerce-delivery-engine' ) : __( 'Send another delivery fee', 'cetech-woocommerce-delivery-engine' ), $first ? null : __( 'It takes the place of the one before.', 'cetech-woocommerce-delivery-engine' ) );
		$this->open_form( self::ACTION_OFFER, $order );
		echo '<table class="form-table" role="presentation">';
		/* translators: %s: currency */
		AdminFormHelper::text_field( 'amount', sprintf( __( 'Delivery fee in %s', 'cetech-woocommerce-delivery-engine' ), $order->get_currency() ), '', true, __( 'Everything the customer pays for the delivery, with any tax inside it. Use 0 when this delivery is free.', 'cetech-woocommerce-delivery-engine' ) );
		AdminFormHelper::textarea_field( 'note', __( 'Note to the customer', 'cetech-woocommerce-delivery-engine' ), '', 4, __( 'For example how it travels and how long it takes. The customer reads this.', 'cetech-woocommerce-delivery-engine' ) );
		AdminFormHelper::number_field( 'valid_days', __( 'Days to answer', 'cetech-woocommerce-delivery-engine' ), FeeAfterOrderSettings::load()->valid_days, 0, __( 'Use 0 when the offer does not end.', 'cetech-woocommerce-delivery-engine' ) );
		echo '</table><p><button type="submit" class="button button-primary">' . esc_html__( 'Send to the customer', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';
		AdminPageLayout::close_section();
	}

	private function render_answer_form( WC_Order $order, FeeArrangement $arrangement ): void {
		AdminPageLayout::open_section( __( 'The customer answered by phone or message', 'cetech-woocommerce-delivery-engine' ), __( 'Record it here. The history shows that you did.', 'cetech-woocommerce-delivery-engine' ) );
		$this->open_form( self::ACTION_ANSWER, $order );
		echo '<input type="hidden" name="offer_number" value="' . esc_attr( (string) $arrangement->offer_number ) . '" />';
		if ( FeeStatus::Offered === $arrangement->status ) {
			/* translators: %s: amount */
			echo '<p><label><input type="radio" name="answer" value="accept" required /> ' . esc_html( sprintf( __( 'Accepts the delivery fee of %s', 'cetech-woocommerce-delivery-engine' ), FeeAfterOrderService::price( $order, (string) $arrangement->amount ) ) ) . '</label></p>';
		}
		$places = ( $this->service )()->pickup_places();
		if ( [] !== $places ) {
			echo '<p><label><input type="radio" name="answer" value="collect" required /> ' . esc_html__( 'Collects at', 'cetech-woocommerce-delivery-engine' ) . '</label> <select name="pickup_location_id" aria-label="' . esc_attr__( 'Pickup Location', 'cetech-woocommerce-delivery-engine' ) . '">';
			foreach ( $places as $place ) {
				echo '<option value="' . esc_attr( (string) $place['id'] ) . '">' . esc_html( $place['name'] ) . '</option>';
			}
			echo '</select></p>';
		}
		if ( FeeStatus::Declined !== $arrangement->status ) {
			echo '<p><label><input type="radio" name="answer" value="decline" required /> ' . esc_html__( 'Wants neither', 'cetech-woocommerce-delivery-engine' ) . '</label></p>';
		}
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save the answer', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';
		AdminPageLayout::close_section();
	}

	private function render_settings(): void {
		$settings = FeeAfterOrderSettings::load();
		$options  = [];
		foreach ( ( $this->offers )()->list( [ 'status' => RecordStatus::Active->value, 'limit' => 200 ] ) as $offer ) {
			if ( RecordStatus::Active->value === (string) ( $offer['status'] ?? '' ) && DeliveryRoute::StorePickup->value !== (string) ( $offer['route'] ?? '' ) ) {
				$options[ (string) $offer['id'] ] = (string) ( $offer['public_label'] ?: $offer['internal_name'] ?? $offer['code'] ?? '' );
			}
		}
		$countries = array_intersect_key( WooCommerceCountryCatalog::options(), array_flip( array_unique( [ WC()->countries->get_base_country(), ...array_keys( WC()->countries->get_shipping_countries() ), ...$settings->countries ] ) ) );
		$chosen    = [] === $settings->countries ? [ WC()->countries->get_base_country() ] : $settings->countries;

		AdminPageLayout::open_section( __( 'Settings', 'cetech-woocommerce-delivery-engine' ) );
		$this->open_form( self::ACTION_SETTINGS );
		echo '<table class="form-table" role="presentation">';
		AdminFormHelper::checkbox_group_field( 'offer_ids', __( 'Delivery Options that may be ordered without a price', 'cetech-woocommerce-delivery-engine' ), $options, array_map( 'strval', $settings->offer_ids ), __( 'Only where no Delivery Charge fits the address. Where there is a price, customers see and pay it as usual. With none ticked, nothing changes in your shop.', 'cetech-woocommerce-delivery-engine' ) );
		echo '<tr><th scope="row"><label for="countries">' . esc_html__( 'Countries', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td><select id="countries" name="countries[]" multiple size="' . esc_attr( (string) min( 8, max( 2, count( $countries ) ) ) ) . '" style="min-width:16em">';
		foreach ( $countries as $code => $name ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( in_array( $code, $chosen, true ), true, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Customers must also give their region or town, so that you can work out the fee.', 'cetech-woocommerce-delivery-engine' ) . '</p></td></tr>';
		AdminFormHelper::number_field( 'valid_days', __( 'Days to answer', 'cetech-woocommerce-delivery-engine' ), $settings->valid_days, 0, __( 'How long a customer can accept a fee. You can change it for each order. Use 0 when offers do not end.', 'cetech-woocommerce-delivery-engine' ) );
		AdminFormHelper::select_field(
			'decline_rule',
			__( 'If the customer does not accept the fee', 'cetech-woocommerce-delivery-engine' ),
			[
				DeclineRule::Contact->value     => __( 'They can collect, or you contact them', 'cetech-woocommerce-delivery-engine' ),
				DeclineRule::FullRefund->value  => __( 'They can collect, or get everything back', 'cetech-woocommerce-delivery-engine' ),
				DeclineRule::CollectOnly->value => __( 'They can only collect', 'cetech-woocommerce-delivery-engine' ),
			],
			$settings->decline_rule->value,
			__( 'Customers read this before they order and again with the fee. The plugin never refunds by itself: you do that in WooCommerce.', 'cetech-woocommerce-delivery-engine' )
		);
		echo '</table><p><button type="submit" class="button button-primary">' . esc_html__( 'Save settings', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';
		AdminPageLayout::close_section();
	}

	private function open_form( string $action, ?WC_Order $order = null ): void {
		echo '<form method="post" action="' . esc_url( AdminPageRenderer::list_url( self::SLUG ) ) . '">';
		AdminFormHelper::nonce_field( $action );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( $action ) . '" />';
		if ( null !== $order ) {
			echo '<input type="hidden" name="order_id" value="' . esc_attr( (string) $order->get_id() ) . '" />';
		}
	}

	/** On WooCommerce's own order screen, for the order and for its delivery fee order. */
	public function render_order_box( mixed $order ): void {
		if ( ! $order instanceof WC_Order || ! current_user_can( self::CAPABILITY ) || AdminPageAccess::current_user_is_restricted() ) {
			return;
		}

		$main_order_id = FeeArrangementStore::main_order_id( $order );
		$arrangement   = $main_order_id > 0 ? null : FeeArrangementStore::read( $order );

		if ( null === $arrangement && $main_order_id < 1 ) {
			return;
		}

		echo '<div class="cetech-de-order-fee"><h3>' . esc_html__( 'Delivery fee', 'cetech-woocommerce-delivery-engine' ) . '</h3><p>';
		/* translators: %d: order number */
		echo esc_html( null === $arrangement ? sprintf( __( 'This order is the delivery fee for order %d.', 'cetech-woocommerce-delivery-engine' ), $main_order_id ) : FeeStatusText::label( $arrangement ) );
		echo '<br /><a href="' . esc_url( self::order_url( $main_order_id > 0 ? $main_order_id : $order->get_id() ) ) . '">' . esc_html__( 'Open the delivery fee', 'cetech-woocommerce-delivery-engine' ) . '</a></p></div>';
	}
}
