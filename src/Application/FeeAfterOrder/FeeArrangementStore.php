<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\FeeAfterOrder;

use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeStatus;
use WC_Order;

/**
 * Keeps the agreement on the order itself, through WooCommerce, so it works with both ways
 * WooCommerce can store orders and needs no table of its own.
 */
final class FeeArrangementStore {

	public const META = '_cetech_de_fee_arrangement';

	/** The status alone, so staff lists can be found without reading every order. */
	public const META_STATUS = '_cetech_de_fee_status';

	/** On a delivery fee order: the order whose delivery it pays for. */
	public const META_FOR_ORDER = '_cetech_de_fee_for_order';

	private function __construct() {
	}

	public static function read( WC_Order $order ): ?FeeArrangement {
		$stored = $order->get_meta( self::META, true );

		return is_string( $stored ) && '' !== $stored ? FeeArrangement::from_array( json_decode( $stored, true ) ) : null;
	}

	public static function write( WC_Order $order, FeeArrangement $arrangement ): void {
		$order->update_meta_data( self::META, (string) wp_json_encode( $arrangement->to_array() ) );
		$order->update_meta_data( self::META_STATUS, $arrangement->status->value );
		$order->save_meta_data();
	}

	/** Removes what may name the customer. Something unreadable goes whole. */
	public static function erase_customer_details( WC_Order $order ): void {
		$arrangement = self::read( $order );

		if ( null !== $arrangement ) {
			self::write( $order, $arrangement->without_note() );
		} elseif ( '' !== (string) $order->get_meta( self::META, true ) ) {
			self::forget( $order );
		}
	}

	public static function forget( WC_Order $order ): void {
		$order->delete_meta_data( self::META );
		$order->delete_meta_data( self::META_STATUS );
		$order->save_meta_data();
	}

	/** Whether any delivery of this order was sold without a price. */
	public static function applies_to( WC_Order $order ): bool {
		foreach ( $order->get_items( 'shipping' ) as $line ) {
			if ( FeeAfterOrder::is_marked( $line ) ) {
				return true;
			}
		}

		return false;
	}

	/** The order a delivery fee order belongs to, or 0. */
	public static function main_order_id( WC_Order $order ): int {
		return max( 0, (int) $order->get_meta( self::META_FOR_ORDER, true ) );
	}

	/** An agreed fee that is paid together with the goods and is not paid yet. */
	public static function fee_to_collect( WC_Order $order ): float {
		$arrangement = self::read( $order );

		if ( null === $arrangement || FeeStatus::Settled !== $arrangement->status || $arrangement->fee_order_id < 1 ) {
			return 0.0;
		}

		$fee_order = wc_get_order( $arrangement->fee_order_id );

		return $fee_order instanceof WC_Order && null === $fee_order->get_date_paid() && ! $fee_order->has_status( [ 'cancelled', 'refunded', 'failed' ] ) ? (float) $fee_order->get_total() : 0.0;
	}
}
