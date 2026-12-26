<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseDates;

/**
 * The Delivery Options whose promised date counts from the payment, not from the order.
 * Staff tick them under Delivery promises. None is ticked to begin with.
 */
final class PaymentDateOptions {

	public const OPTION = 'cetech_de_payment_date_options';

	private const MAX = 200;

	/** @return list<int> Delivery Option ids. */
	public function ids(): array {
		return self::clean( get_option( self::OPTION, [] ) );
	}

	public function includes( ?int $delivery_option_id ): bool {
		return null !== $delivery_option_id && in_array( $delivery_option_id, $this->ids(), true );
	}

	/**
	 * True when the ids are saved, also when they were the same already.
	 *
	 * @param list<int> $ids
	 */
	public function save( array $ids ): bool {
		$ids = self::clean( $ids );
		update_option( self::OPTION, $ids, false );

		return $ids === $this->ids();
	}

	/** @return list<int> */
	private static function clean( mixed $ids ): array {
		$ids = array_filter( array_map( 'intval', array_filter( is_array( $ids ) ? $ids : [], 'is_numeric' ) ), static fn ( int $id ): bool => $id > 0 );
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );

		return array_slice( $ids, 0, self::MAX );
	}
}
