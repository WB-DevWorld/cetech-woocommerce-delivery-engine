<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Returns;

/** Where returned goods are. It says nothing about money: a refund is made in WooCommerce. */
enum ReturnStatus: string {

	/** The customer asked for it. The shop has not answered yet. */
	case Requested = 'requested';
	case Expected  = 'expected';
	case OnTheWay  = 'on_the_way';
	case Received  = 'received';
	case Completed = 'completed';
	case Cancelled = 'cancelled';

	/** @return list<self> */
	public static function open(): array {
		return [ self::Requested, self::Expected, self::OnTheWay, self::Received ];
	}

	public function is_open(): bool {
		return in_array( $this, self::open(), true );
	}

	/** Received may go back to expected, for goods marked as arrived by mistake. */
	public function may_become( self $next ): bool {
		return match ( $this ) {
			self::Requested => in_array( $next, [ self::Expected, self::Cancelled ], true ),
			self::Expected => in_array( $next, [ self::OnTheWay, self::Received, self::Cancelled ], true ),
			self::OnTheWay => in_array( $next, [ self::Received, self::Cancelled ], true ),
			self::Received => in_array( $next, [ self::Expected, self::Completed ], true ),
			self::Completed, self::Cancelled => false,
		};
	}

	/** Presentation only. */
	public function label(): string {
		return match ( $this ) {
			self::Requested => __( 'Requested by the customer', 'cetech-woocommerce-delivery-engine' ),
			self::Expected  => __( 'Waiting for the goods', 'cetech-woocommerce-delivery-engine' ),
			self::OnTheWay  => __( 'On the way back', 'cetech-woocommerce-delivery-engine' ),
			self::Received  => __( 'Arrived at the shop', 'cetech-woocommerce-delivery-engine' ),
			self::Completed => __( 'Return finished', 'cetech-woocommerce-delivery-engine' ),
			self::Cancelled => __( 'Return cancelled', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
