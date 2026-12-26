<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Presentation\Admin\Returns\ReturnsPage;
use CetechDeliveryEngine\Presentation\Admin\Rider\RidersPage;

/**
 * The list a member of staff came from, with its filters and page, so "Back to …" puts them back
 * exactly there. It travels in the address and in every form of the shipment page.
 *
 * Only the pages and filters named here are accepted. It never holds a web address. ReturnToCaller is
 * the other way back: to another system that sent staff here.
 */
final class StaffReturn {

	public const PARAM = 'cetech_de_list';

	public const WORK      = 'work';
	public const TODAY     = 'today';
	public const SHIPMENTS = 'shipments';
	public const ATTENTION = 'attention';
	public const RIDERS    = 'riders';
	public const RETURNS   = 'returns';
	public const ORDER     = 'order';

	private const FILTERS = [
		self::WORK      => [ 'stage', 's', 'paged' ],
		self::TODAY     => [ 'view', 'area' ],
		self::SHIPMENTS => [ 's', 'status', 'paged' ],
		self::ATTENTION => [],
		self::RIDERS    => [ 'rider' ],
		self::RETURNS   => [ 'return' ],
		self::ORDER     => [ 'id' ],
	];

	/**
	 * @param array<string, string> $filters
	 */
	private function __construct(
		public readonly string $place,
		public readonly array $filters
	) {
	}

	/**
	 * @param array<string, string|int> $filters Empty values are left out.
	 */
	public static function to( string $place, array $filters = [] ): self {
		if ( ! isset( self::FILTERS[ $place ] ) ) {
			return new self( self::WORK, [] );
		}

		$kept = [];

		foreach ( self::FILTERS[ $place ] as $name ) {
			$value = isset( $filters[ $name ] ) && is_scalar( $filters[ $name ] ) ? sanitize_text_field( (string) $filters[ $name ] ) : '';

			if ( '' !== $value ) {
				$kept[ $name ] = mb_substr( $value, 0, 100 );
			}
		}

		return new self( $place, $kept );
	}

	/**
	 * Read from this request. Without one, staff go back to their work.
	 */
	public static function from_request(): self {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses a link, changes nothing.
		$raw = isset( $_REQUEST[ self::PARAM ] ) && is_string( $_REQUEST[ self::PARAM ] ) ? (string) wp_unslash( $_REQUEST[ self::PARAM ] ) : '';

		$parts = explode( '?', $raw, 2 );
		parse_str( $parts[1] ?? '', $filters );

		return self::to( $parts[0], $filters );
	}

	public function value(): string {
		return [] === $this->filters ? $this->place : $this->place . '?' . http_build_query( $this->filters );
	}

	/**
	 * For AdminActionHandler::redirect() and add_query_arg(), which expect encoded values.
	 *
	 * @return array<string, string>
	 */
	public function args(): array {
		return [ self::PARAM => rawurlencode( $this->value() ) ];
	}

	/** Escaped hidden field for a form. */
	public function field_html(): string {
		return '<input type="hidden" name="' . esc_attr( self::PARAM ) . '" value="' . esc_attr( $this->value() ) . '" />';
	}

	/**
	 * @param int $shipment_id The row to return to, so the place in a long list is kept.
	 */
	public function url( int $shipment_id = 0 ): string {
		if ( self::ORDER === $this->place ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) ( $this->filters['id'] ?? 0 ) ) : null;

			return $order instanceof \WC_Order ? (string) $order->get_edit_order_url() : self::to( self::WORK )->url();
		}

		$page = match ( $this->place ) {
			self::TODAY     => TodaysDeliveriesPage::SLUG,
			self::SHIPMENTS => ShipmentsPage::SLUG,
			self::ATTENTION => NeedsAttentionPage::SLUG,
			self::RIDERS    => RidersPage::SLUG,
			self::RETURNS   => ReturnsPage::SLUG,
			default         => DeliveryWorkPage::SLUG,
		};

		$url = add_query_arg( [ 'page' => $page ] + array_map( 'rawurlencode', $this->filters ), admin_url( 'admin.php' ) );

		return $shipment_id > 0 ? $url . '#' . self::row_id( $shipment_id ) : $url;
	}

	public static function row_id( int $shipment_id ): string {
		return 'cetech-de-row-' . $shipment_id;
	}

	public function label(): string {
		return match ( $this->place ) {
			self::TODAY     => __( "Back to Today's Deliveries", 'cetech-woocommerce-delivery-engine' ),
			self::SHIPMENTS => __( 'Back to Shipments', 'cetech-woocommerce-delivery-engine' ),
			self::ATTENTION => __( 'Back to Needs Attention', 'cetech-woocommerce-delivery-engine' ),
			self::RIDERS    => isset( $this->filters['rider'] ) ? __( 'Back to the rider', 'cetech-woocommerce-delivery-engine' ) : __( 'Back to Riders', 'cetech-woocommerce-delivery-engine' ),
			self::RETURNS   => __( 'Back to Returns', 'cetech-woocommerce-delivery-engine' ),
			self::ORDER     => __( 'Back to the order', 'cetech-woocommerce-delivery-engine' ),
			default         => __( 'Back to Delivery Work', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	/**
	 * The address of a shipment's own page that remembers this list.
	 *
	 * @param array<string, string> $extra
	 */
	public function shipment_url( int $shipment_id, array $extra = [] ): string {
		return add_query_arg( [ 'page' => ShipmentsPage::SLUG, 'shipment' => (string) $shipment_id ] + $extra + $this->args(), admin_url( 'admin.php' ) );
	}

	public function create_url( int $order_id ): string {
		return add_query_arg( $this->args(), ShipmentsPage::create_from_order_url( $order_id ) );
	}
}
