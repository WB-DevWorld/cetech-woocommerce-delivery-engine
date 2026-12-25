<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\FeeAfterOrder;

use WC_Order;
use WC_Order_Item_Shipping;

/**
 * Makes the separate WooCommerce order that carries only the agreed delivery fee, so the fee is paid,
 * shown and given back with WooCommerce's own tools. The first order is never repriced.
 */
final class FeeOrderFactory {

	public const METHOD_ID = 'cetech_de_fee_after_order';

	public const CREATED_VIA = 'cetech_de_fee_after_order';

	/**
	 * @param string $amount What the customer pays in the end, with any tax inside it.
	 * @param bool $collected_with_goods The customer pays at the door, as for the goods.
	 */
	public function create( WC_Order $for, string $amount, bool $collected_with_goods ): WC_Order {
		$order = new WC_Order();
		$order->set_created_via( self::CREATED_VIA );
		$order->set_customer_id( $for->get_customer_id() );
		$order->set_currency( $for->get_currency() );
		$order->set_prices_include_tax( $for->get_prices_include_tax() );
		$order->set_address( $for->get_address( 'billing' ), 'billing' );
		$order->set_address( $for->get_address( 'shipping' ), 'shipping' );
		$order->update_meta_data( FeeArrangementStore::META_FOR_ORDER, (string) $for->get_id() );

		if ( 'yes' === $for->get_meta( 'is_vat_exempt', true ) ) {
			$order->update_meta_data( 'is_vat_exempt', 'yes' );
		}

		$line = new WC_Order_Item_Shipping();
		$line->set_method_id( self::METHOD_ID );
		/* translators: %s: order number */
		$line->set_method_title( sprintf( __( 'Delivery fee for order %s', 'cetech-woocommerce-delivery-engine' ), $for->get_order_number() ) );
		$line->set_total( $this->without_tax( $for, $order, $amount ) );
		$order->add_item( $line );

		if ( $collected_with_goods ) {
			$order->set_payment_method( $for->get_payment_method() );
			$order->set_payment_method_title( $for->get_payment_method_title() );
		}

		$order->calculate_totals( true );

		if ( $collected_with_goods ) {
			$order->set_status( 'on-hold', __( 'The customer pays this delivery fee together with the goods.', 'cetech-woocommerce-delivery-engine' ) );
		}

		$order->save();

		if ( wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) !== wc_format_decimal( $amount, wc_get_price_decimals() ) ) {
			$order->delete( true );
			throw new \RuntimeException( 'The delivery fee order did not add up to the agreed fee.' );
		}

		return $order;
	}

	/** Staff name one amount for the customer, so any shipping tax has to come out of it. */
	private function without_tax( WC_Order $for, WC_Order $fee_order, string $amount ): string {
		if ( ! wc_tax_enabled() || 'yes' === $for->get_meta( 'is_vat_exempt', true ) ) {
			return $amount;
		}

		$class = (string) get_option( 'woocommerce_shipping_tax_class' );
		// Without products WooCommerce uses the standard rate where a shop follows the products' tax class.
		$rates = \WC_Tax::find_shipping_rates( array_merge( $fee_order->get_taxable_location(), [ 'tax_class' => 'inherit' === $class ? '' : $class ] ) );
		$tax   = array_sum( \WC_Tax::calc_tax( (float) $amount, $rates, true ) );

		return (string) wc_format_decimal( (float) $amount - $tax );
	}
}
