<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Application\Order\PromiseOrderFreezeReader;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRangeFormatter;

/**
 * Staff order view of the promise frozen at placement (lane L2a deliverable 3). An admin-only
 * side meta box on the order edit screen, Classic and HPOS. It shows exactly what the order froze,
 * in the shared customer wording, with the rule reference and runtime id for audit. It never
 * recomputes from current rules and does not touch the shared delivery snapshot display.
 */
final class FrozenPromiseOrderMetaBox {

	public const ID = 'cetech-de-frozen-promise';

	public function __construct( private PromiseOrderFreezeReader $reader, private PromiseDateRangeFormatter $formatter ) {}

	public function register(): void {
		add_action( 'add_meta_boxes', [ $this, 'add' ], 30, 0 );
	}

	public function add(): void {
		if ( ! function_exists( 'add_meta_box' ) ) { return; }
		foreach ( self::screens() as $screen ) {
			add_meta_box( self::ID, __( 'Promised delivery dates', 'cetech-woocommerce-delivery-engine' ), [ $this, 'render' ], $screen, 'side', 'default' );
		}
	}

	public function render( mixed $post_or_order ): void {
		echo $this->html( self::order_id( $post_or_order ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escapes every value.
	}

	public function html( int $order_id ): string {
		if ( $order_id < 1 || ! function_exists( 'current_user_can' ) || ! ( current_user_can( 'edit_shop_order', $order_id ) || current_user_can( 'manage_woocommerce' ) ) ) { return ''; }
		$snapshot = $this->reader->snapshot( $order_id );
		if ( null === $snapshot ) {
			return '<p>' . esc_html__( 'No promised delivery date was frozen for this order.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		if ( [] === $snapshot['groups'] ) {
			return '<p>' . esc_html__( 'Checked when the order was placed: no promise rule applied, so the order shows the delivery estimate text.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		$out = '<ul class="cetech-de-frozen-promise">';
		foreach ( $snapshot['groups'] as $group => $display ) {
			/* translators: %s: a delivery group identifier. */
			$out .= '<li><strong>' . esc_html( sprintf( __( 'Delivery group %s', 'cetech-woocommerce-delivery-engine' ), (string) $group ) ) . '</strong><br>'
				. esc_html( $this->formatter->format( $display ) ) . '<br><small>'
				/* translators: %s: the promise rule reference, for example promise:site:<id>. */
				. esc_html( sprintf( __( 'Rule: %s', 'cetech-woocommerce-delivery-engine' ), $display->rule_reference ) ) . '</small></li>';
		}
		$out .= '</ul><p><small>'
			/* translators: %s: the time-zone data and calculation identity, for example tz-2025.2-c1. */
			. esc_html( sprintf( __( 'Frozen when the order was placed (%s). Later rule changes do not move these dates.', 'cetech-woocommerce-delivery-engine' ), $snapshot['runtime'] ) ) . '</small></p>';

		return $out;
	}

	/** @return list<string> */
	private static function screens(): array {
		$screens = [ 'shop_order' ];
		if ( function_exists( 'wc_get_page_screen_id' ) ) { $hpos = wc_get_page_screen_id( 'shop-order' ); if ( is_string( $hpos ) && '' !== $hpos && 'shop_order' !== $hpos ) { $screens[] = $hpos; } }

		return $screens;
	}

	private static function order_id( mixed $post_or_order ): int {
		if ( $post_or_order instanceof \WC_Order ) { return $post_or_order->get_id(); }
		if ( is_object( $post_or_order ) && isset( $post_or_order->ID ) ) { return (int) $post_or_order->ID; }

		return 0;
	}
}
