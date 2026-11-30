<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend\PromiseDates;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;

/**
 * Opens the promise cart-line scope around the two WooCommerce hooks whose listeners print a
 * line's delivery summary from the line's stored copy:
 *
 * - `woocommerce_after_cart_item_name` (priority 20): the Classic cart line summary;
 * - `woocommerce_get_item_data` (priority 10): the item data rows of the mini-cart and the Classic
 *   checkout order review.
 *
 * The scope opens one priority earlier and closes one priority later, so only those listeners see
 * it. Registered only while `enable_promised_dates` is on.
 */
final class PromiseCartLineScope {

	public const CART_LINE_HOOK = 'woocommerce_after_cart_item_name';
	public const ITEM_DATA_HOOK = 'woocommerce_get_item_data';

	public function register(): void {
		add_action( self::CART_LINE_HOOK, [ $this, 'enter_cart_line' ], 19, 2 );
		add_action( self::CART_LINE_HOOK, [ $this, 'leave_cart_line' ], 21, 0 );
		add_filter( self::ITEM_DATA_HOOK, [ $this, 'enter_item_data' ], 9, 2 );
		add_filter( self::ITEM_DATA_HOOK, [ $this, 'leave_item_data' ], 11, 1 );
	}

	/**
	 * @param mixed $cart_item
	 * @param mixed $cart_item_key
	 */
	public function enter_cart_line( $cart_item = null, $cart_item_key = '' ): void {
		unset( $cart_item_key );
		if ( is_array( $cart_item ) ) {
			PromiseDateSurfaces::enter_cart_line( $cart_item );

			return;
		}

		PromiseDateSurfaces::leave_cart_line();
	}

	public function leave_cart_line(): void {
		PromiseDateSurfaces::leave_cart_line();
	}

	/**
	 * @param mixed $item_data
	 * @param mixed $cart_item
	 *
	 * @return mixed
	 */
	public function enter_item_data( $item_data, $cart_item = null ) {
		$this->enter_cart_line( $cart_item );

		return $item_data;
	}

	/**
	 * @param mixed $item_data
	 *
	 * @return mixed
	 */
	public function leave_item_data( $item_data ) {
		PromiseDateSurfaces::leave_cart_line();

		return $item_data;
	}
}
