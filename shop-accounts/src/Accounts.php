<?php

declare(strict_types=1);

namespace CetechShopAccounts;

/** Which accounts the rule is about, and whether something of theirs is still open. */
final class Accounts {

	/** Order statuses after which nothing more happens. Every other status, also an unknown one, counts as open. */
	private const FINISHED = [ 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed' ];

	/**
	 * WooCommerce's own setting, WooCommerce > Settings > Accounts & Privacy > Retain inactive accounts.
	 *
	 * @return array{number: int, unit: string}|null Null when accounts are kept for good.
	 */
	public static function period(): ?array {
		$option = wc_parse_relative_date_option( get_option( 'woocommerce_delete_inactive_accounts' ) );
		$number = (int) $option['number'];
		return $number > 0 && in_array( $option['unit'], [ 'days', 'weeks', 'months', 'years' ], true )
			? [ 'number' => $number, 'unit' => $option['unit'] ]
			: null;
	}

	/** Every role of the account must be one that WooCommerce cleans up, so staff and trade buyers are never touched. */
	public static function follows_rule( \WP_User $user ): bool {
		$roles = array_map( 'strtolower', Cleanup::roles() );
		return [] !== $user->roles && [] === array_diff( array_map( 'strtolower', $user->roles ), $roles );
	}

	public static function has_open_business( int $user_id ): bool {
		$open = array_values( array_diff( array_keys( wc_get_order_statuses() ), self::FINISHED, [ 'wc-checkout-draft' ] ) );
		$ids  = [ 'customer_id' => $user_id, 'type' => 'shop_order', 'return' => 'ids' ];
		$busy = [] !== wc_get_orders( $ids + [ 'status' => $open, 'limit' => 1 ] )
			|| self::has_open_return( array_map( 'absint', (array) wc_get_orders( $ids + [ 'limit' => -1 ] ) ) );

		/**
		 * Lets another plugin keep an account, for example while a repair or a refund is running.
		 *
		 * @param bool $busy    Whether an order or return is open.
		 * @param int  $user_id The account.
		 */
		return (bool) apply_filters( 'cetech_shop_accounts_has_open_business', $busy, $user_id );
	}

	/**
	 * Returns are kept by the Delivery Engine, in its own table. Without that table there are none.
	 *
	 * @param int[] $order_ids
	 */
	private static function has_open_return( array $order_ids ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'delivery_engine_returns';
		if ( [] === $order_ids || $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return false;
		}
		$places = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );
		$found  = $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL
			$wpdb->prepare( "SELECT id FROM %i WHERE status NOT IN ('completed','cancelled') AND order_id IN ($places) LIMIT 1", $table, ...$order_ids )
		);
		// A question that failed is not a "no".
		return null !== $found || '' !== $wpdb->last_error;
	}
}
