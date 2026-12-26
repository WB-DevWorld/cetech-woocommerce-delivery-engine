<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

/**
 * Finds the orders staff mean when they type a number, a customer's name or a phone number.
 */
final class OrderFinder {

	/** Enough for a common family name. The newest orders win. */
	private const LIMIT = 200;

	/** A shorter number is an order number, never a phone number. */
	private const PHONE_DIGITS = 7;

	/** The end of a phone number is the same with and without its country code. */
	private const PHONE_END = 9;

	/** @var \Closure(string): list<int> */
	private readonly \Closure $orders;

	/**
	 * @param (\Closure(string): list<int>)|null $orders Searches the customers of orders. WooCommerce's own search when left out.
	 */
	public function __construct( ?\Closure $orders = null ) {
		$this->orders = $orders ?? self::search_woocommerce( ... );
	}

	/** What staff typed, without "Order" or "#" before a number. */
	public static function clean( string $typed ): string {
		$typed = trim( $typed );
		$words = array_unique( [ 'order', 'commande', mb_strtolower( trim( str_replace( '%s', '', __( 'Order %s', 'cetech-woocommerce-delivery-engine' ) ) ) ) ] );
		$words = implode( '|', array_map( static fn ( string $word ): string => preg_quote( $word, '/' ), array_filter( $words, static fn ( string $word ): bool => '' !== $word ) ) );

		return 1 === preg_match( '/^(?:(?:' . $words . ')\s*)?#?\s*(\d+(?:-[a-z]\d*)?)$/iu', $typed, $match ) ? $match[1] : $typed;
	}

	/** The order with exactly this number, or 0 when the text is no order number. */
	public function by_number( string $search ): int {
		if ( ! ctype_digit( $search ) || strlen( $search ) > 18 ) {
			return 0;
		}

		// Plugins that give orders their own numbers translate them here, as WooCommerce's own order tracking asks them to.
		return max( 0, (int) apply_filters( 'woocommerce_shortcode_order_tracking_order_id', $search ) );
	}

	/**
	 * @param string $search Text from clean().
	 *
	 * @return list<int> Order ids.
	 */
	public function ids( string $search ): array {
		$found = [ $this->by_number( $search ) ];

		foreach ( self::customer_terms( $search ) as $term ) {
			$found = array_merge( $found, array_slice( ( $this->orders )( $term ), 0, self::LIMIT ) );
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $found ), static fn ( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * @return list<string>
	 */
	private static function customer_terms( string $search ): array {
		if ( 1 !== preg_match( '/^[\d\s()+.\/-]+$/', $search ) ) {
			return mb_strlen( $search ) < 2 || 1 === preg_match( '/^\d+-[a-z]\d*$/i', $search ) ? [] : [ $search ];
		}

		$digits = (string) preg_replace( '/\D/', '', $search );

		return strlen( $digits ) < self::PHONE_DIGITS ? [] : array_values( array_unique( [ $search, substr( $digits, -self::PHONE_END ) ] ) );
	}

	/**
	 * @return list<int>
	 */
	private static function search_woocommerce( string $term ): array {
		if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$ids = wc_get_orders(
				[
					's'             => $term,
					'search_filter' => 'customers',
					'type'          => 'shop_order',
					'limit'         => self::LIMIT,
					'orderby'       => 'id',
					'order'         => 'DESC',
					'return'        => 'ids',
				]
			);
		} else {
			$ids = function_exists( 'wc_order_search' ) ? wc_order_search( $term ) : [];
			rsort( $ids );
		}

		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : [];
	}
}
