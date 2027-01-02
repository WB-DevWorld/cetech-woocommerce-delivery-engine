<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Returns;

use WC_Order;

/** What customers wrote when they asked for a return. Kept with the order, so staff can't change it. */
final class ReturnRequestWords {

	public const META_KEY = '_cetech_de_return_requests';

	private function __construct() {
	}

	public static function add( WC_Order $order, int $return_id, string $words ): void {
		if ( '' !== $words ) {
			$order->update_meta_data( self::META_KEY, [ $return_id => $words ] + self::all( $order ) );
			$order->save_meta_data();
		}
	}

	public static function read( ?WC_Order $order, int $return_id ): string {
		return null === $order ? '' : self::all( $order )[ $return_id ] ?? '';
	}

	/** The caller saves the order. */
	public static function erase( WC_Order $order ): void {
		$order->delete_meta_data( self::META_KEY );
	}

	/** @return array<int, string> By return. */
	private static function all( WC_Order $order ): array {
		$stored = $order->get_meta( self::META_KEY );

		return is_array( $stored ) ? array_filter( $stored, is_string( ... ) ) : [];
	}
}
