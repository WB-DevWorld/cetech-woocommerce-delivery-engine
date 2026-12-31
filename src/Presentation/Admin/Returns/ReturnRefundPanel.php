<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Returns;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Application\Returns\ReturnRefund;
use CetechDeliveryEngine\Application\Returns\ReturnRefused;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ItemCondition;
use CetechDeliveryEngine\Domain\Returns\ReturnItem;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use WC_Order;

/**
 * "Give money back" on a return whose goods arrived: first choose for what, then confirm the exact amount.
 * The first step only reads, so it is an ordinary address. ReturnsPage handles the second.
 */
final class ReturnRefundPanel {

	public const BY_GATEWAY = 'gateway';
	public const BY_HAND    = 'hand';

	private const ITEMS    = 'refund_items';
	private const DELIVERY = 'refund_delivery';

	public function __construct( private readonly ReturnRefund $refunds ) {
	}

	/**
	 * @param array<string, mixed>  $get       The unslashed address of the page.
	 * @param \Closure(string): void $open_form Prints the start of a form with the fields each step of this return needs.
	 */
	public function render( GoodsReturn $return, WC_Order $order, array $get, \Closure $open_form ): void {
		if ( ! current_user_can( ReturnRefund::CAPABILITY ) ) {
			return;
		}
		AdminPageLayout::open_section( __( 'Give money back', 'cetech-woocommerce-delivery-engine' ) );
		if ( ! ReturnRefund::has_money( $order ) ) {
			echo '<p>' . esc_html( null === $order->get_date_paid() ? __( 'WooCommerce has no payment for this order, so there is nothing to refund here.', 'cetech-woocommerce-delivery-engine' ) : __( 'Everything the customer paid for this order was given back already.', 'cetech-woocommerce-delivery-engine' ) ) . '</p>';
		} else {
			$plan = null;
			if ( isset( $get[ self::ITEMS ] ) || isset( $get[ self::DELIVERY ] ) ) {
				try {
					$plan = $this->refunds->plan( $return, $order, self::quantities( $get ), self::with_delivery( $get ) );
				} catch ( ReturnRefused ) {
					AdminPageLayout::render_info_notice( __( 'Choose at least one product or the delivery charge. No more than arrived and was not refunded yet.', 'cetech-woocommerce-delivery-engine' ), 'warning' );
				}
			}
			null === $plan ? $this->render_choice( $return, $order ) : $this->render_confirmation( $return, $order, $plan, self::quantities( $get ), self::with_delivery( $get ), $open_form );
		}
		$this->render_fee_order( $order );
		AdminPageLayout::close_section();
	}

	private function render_choice( GoodsReturn $return, WC_Order $order ): void {
		$left     = $this->refunds->refundable( $return, $order );
		$delivery = $this->refunds->delivery( $order );
		if ( [] === $left && $delivery <= 0 ) {
			echo '<p>' . esc_html__( 'The goods that arrived were refunded already.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

			return;
		}
		echo '<p>' . esc_html__( 'Choose what you give money back for. You see the amount before anything happens.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( ReturnsPage::SLUG ) . '" /><input type="hidden" name="return" value="' . esc_attr( (string) $return->id ) . '" />';
		foreach ( $return->items as $item ) {
			$most = $left[ $item->order_item_id ] ?? 0;
			if ( $most > 0 ) {
				echo '<p><label>' . esc_html( $item->name ) . ' <input type="number" class="small-text" min="0" max="' . esc_attr( (string) $most ) . '" name="' . esc_attr( self::ITEMS . '[' . $item->order_item_id . ']' ) . '" value="' . esc_attr( (string) $most ) . '" /> / ' . esc_html( (string) $most ) . '</label></p>';
			}
		}
		if ( $delivery > 0 ) {
			/* translators: %s: amount of money */
			echo '<p><label><input type="checkbox" name="' . esc_attr( self::DELIVERY ) . '" value="1" ' . checked( ReturnReason::FeeRefused === $return->reason, true, false ) . ' /> ' . esc_html( sprintf( __( 'Also the delivery charge: %s', 'cetech-woocommerce-delivery-engine' ), self::price( $order, $delivery ) ) ) . '</label></p>';
		}
		submit_button( __( 'Work out the refund', 'cetech-woocommerce-delivery-engine' ), 'secondary', '', true );
		echo '</form>';
	}

	/**
	 * @param array{amount: string, lines: array<int, mixed>} $plan
	 * @param array<int, int>                                 $quantities
	 * @param \Closure(string): void                          $open_form
	 */
	private function render_confirmation( GoodsReturn $return, WC_Order $order, array $plan, array $quantities, bool $with_delivery, \Closure $open_form ): void {
		$amount = self::price( $order, (float) $plan['amount'] );
		$goods  = [];
		foreach ( $return->items as $item ) {
			if ( ( $quantities[ $item->order_item_id ] ?? 0 ) > 0 ) {
				$goods[] = $item->name . ' × ' . $quantities[ $item->order_item_id ];
			}
		}
		if ( $with_delivery ) {
			$goods[] = __( 'the delivery charge', 'cetech-woocommerce-delivery-engine' );
		}
		/* translators: 1: amount of money, 2: what it is for */
		echo '<p><strong>' . esc_html( sprintf( __( 'The customer gets back %1$s for: %2$s.', 'cetech-woocommerce-delivery-engine' ), $amount, implode( ', ', $goods ) ) ) . '</strong></p>';
		$open_form( 'refund' );
		foreach ( $quantities as $id => $quantity ) {
			echo '<input type="hidden" name="' . esc_attr( self::ITEMS . "[{$id}]" ) . '" value="' . esc_attr( (string) $quantity ) . '" />';
		}
		echo $with_delivery ? '<input type="hidden" name="' . esc_attr( self::DELIVERY ) . '" value="1" />' : '';
		echo '<input type="hidden" name="refund_amount" value="' . esc_attr( $plan['amount'] ) . '" />';
		$method = '' === (string) $order->get_payment_method_title() ? __( 'the payment method', 'cetech-woocommerce-delivery-engine' ) : (string) $order->get_payment_method_title();
		if ( ReturnRefund::pays_back_itself( $order ) ) {
			echo '<fieldset><legend>' . esc_html__( 'How does the customer get the money?', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
			/* translators: %s: payment method */
			echo '<p><label><input type="radio" name="refund_by" value="' . esc_attr( self::BY_GATEWAY ) . '" required /> ' . esc_html( sprintf( __( '%s sends it back when you press the button. This can’t be undone.', 'cetech-woocommerce-delivery-engine' ), $method ) ) . '</label></p>';
			echo '<p><label><input type="radio" name="refund_by" value="' . esc_attr( self::BY_HAND ) . '" required /> ' . esc_html__( 'I pay it back by hand. The button only records the refund in WooCommerce.', 'cetech-woocommerce-delivery-engine' ) . '</label></p></fieldset>';
		} else {
			echo '<input type="hidden" name="refund_by" value="' . esc_attr( self::BY_HAND ) . '" />';
			/* translators: 1: payment method, 2: amount of money */
			AdminPageLayout::render_info_notice( sprintf( __( 'No money moves by itself. The order was paid with %1$s, which can’t send money back from here. The button records the refund in WooCommerce; pay the customer %2$s yourself.', 'cetech-woocommerce-delivery-engine' ), $method, $amount ), 'warning' );
		}
		if ( [] !== array_filter( $quantities ) ) {
			$good = [] === array_filter( $return->items, static fn ( ReturnItem $item ): bool => ( $quantities[ $item->order_item_id ] ?? 0 ) > 0 && ItemCondition::Good !== $item->condition );
			echo '<p><label><input type="checkbox" name="refund_restock" value="1" ' . checked( $good, true, false ) . ' /> ' . esc_html__( 'Put these goods back into stock', 'cetech-woocommerce-delivery-engine' ) . '</label></p>';
		}
		echo '<p>' . esc_html__( 'The return is finished with this. WooCommerce tells the customer about a refund by email, if that email is on in your shop.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		/* translators: %s: amount of money */
		submit_button( sprintf( __( 'Refund %s and finish the return', 'cetech-woocommerce-delivery-engine' ), $amount ), 'primary', 'submit', false );
		echo ' <a class="button" href="' . esc_url( ReturnsPage::url( [ 'return' => $return->id ] ) ) . '">' . esc_html__( 'Change it', 'cetech-woocommerce-delivery-engine' ) . '</a></form>';
	}

	/** A delivery fee agreed after the order was paid in an order of its own. */
	private function render_fee_order( WC_Order $order ): void {
		$fee_order = wc_get_order( (int) FeeArrangementStore::read( $order )?->fee_order_id );
		if ( $fee_order instanceof WC_Order && null !== $fee_order->get_date_paid() ) {
			echo '<p><a href="' . esc_url( $fee_order->get_edit_order_url() ) . '">' . esc_html__( 'The delivery fee was paid with an order of its own. To give it back, refund it there.', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
		}
	}

	/** @param array<string, mixed> $post The unslashed form. */
	public function pay( int $id, int $revision, array $post ): GoodsReturn {
		$by = $post['refund_by'] ?? '';
		if ( ! current_user_can( ReturnRefund::CAPABILITY ) ) {
			throw new ReturnRefused( ReturnRefused::NOT_POSSIBLE );
		}
		if ( ! in_array( $by, [ self::BY_GATEWAY, self::BY_HAND ], true ) ) {
			throw new ReturnRefused( ReturnRefused::INCOMPLETE );
		}

		return $this->refunds->pay( $id, $revision, self::quantities( $post ), self::with_delivery( $post ), is_string( $post['refund_amount'] ?? null ) ? $post['refund_amount'] : '', self::BY_GATEWAY === $by, '1' === ( $post['refund_restock'] ?? '' ) );
	}

	public static function price( WC_Order $order, float $amount ): string {
		return html_entity_decode( wp_strip_all_tags( ShopCurrency::price_html( $amount, $order->get_currency() ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<int, int>
	 */
	private static function quantities( array $values ): array {
		return ReturnsPage::quantities( $values, self::ITEMS );
	}

	/** @param array<string, mixed> $values */
	private static function with_delivery( array $values ): bool {
		return '1' === ( $values[ self::DELIVERY ] ?? '' );
	}
}
