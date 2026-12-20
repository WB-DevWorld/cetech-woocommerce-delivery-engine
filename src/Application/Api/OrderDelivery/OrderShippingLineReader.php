<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\OrderDelivery;

/**
 * Reads the order's Delivery Engine shipping lines through WooCommerce CRUD (read only).
 *
 * One line per delivery group, method `delivery_engine_selected_offer`, group identity in the line
 * meta `cetech_de_group_id` (docs/m3-m8/COMMERCE-BRIDGE-INTERFACE.md §2). Pickup is a line of the
 * same method at an explicit zero. Other shipping methods on the order are not ours and are left out.
 */
final class OrderShippingLineReader {

	/** SelectedOfferShippingMethod::METHOD_ID, kept literal so reading never loads the Woo shipping class. */
	public const METHOD_ID = 'delivery_engine_selected_offer';

	/** The group identity meta on each shipping line (DataLifecycleManifest::WOO_META_KEYS). */
	public const GROUP_META_KEY = 'cetech_de_group_id';

	/**
	 * @return list<OrderShippingLine> In WooCommerce's line order.
	 */
	public function delivery_engine_lines( \WC_Order $order ): array {
		$lines = [];
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Shipping || self::METHOD_ID !== (string) $item->get_method_id() ) {
				continue;
			}
			$id = (int) $item->get_id();
			if ( $id <= 0 ) {
				continue;
			}
			$group = $item->get_meta( self::GROUP_META_KEY, true );
			$lines[] = new OrderShippingLine(
				$id,
				is_string( $group ) && '' !== trim( $group ) ? $group : null,
				trim( wp_strip_all_tags( (string) $item->get_name() ) ),
				self::decimal( $item->get_total() ),
				self::decimal( $item->get_total_tax() )
			);
		}

		return $lines;
	}

	/** The same decimal formatting WooCommerce REST v3 applies to shipping-line totals. */
	public static function decimal( mixed $amount ): string {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;

		return (string) wc_format_decimal( is_numeric( $amount ) ? $amount : 0, $decimals );
	}
}
