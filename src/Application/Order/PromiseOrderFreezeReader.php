<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Order;

use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;

/**
 * Reads the promise frozen on a placed order (PromiseOrderFreezeSnapshot). Placed orders always
 * show this value, never one recomputed from current rules. Unknown or malformed values read as
 * empty; nothing is ever thrown to a surface.
 */
final class PromiseOrderFreezeReader implements FrozenOrderPromiseReader {

	private \Closure $load_order;

	/** @param (callable(int): mixed)|null $load_order Only for tests; defaults to wc_get_order(). */
	public function __construct( ?callable $load_order = null ) {
		$this->load_order = \Closure::fromCallable( $load_order ?? static fn( int $id ): mixed => ( function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null ) );
	}

	public function for_order( int $order_id ): array {
		return $this->snapshot( $order_id )['groups'] ?? [];
	}

	/** The whole frozen value, including the runtime id, for the staff order view. */
	public function snapshot( int $order_id ): ?array {
		if ( $order_id < 1 ) { return null; }
		try {
			$order = ( $this->load_order )( $order_id );
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) { return null; }

			return PromiseOrderFreezeSnapshot::decode( $order->get_meta( self::META_KEY, true ) );
		} catch ( \Throwable ) {
			return null;
		}
	}
}
