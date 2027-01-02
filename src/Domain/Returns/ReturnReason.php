<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Returns;

/** Why goods come back: after a delivery or pickup, or because the delivery did not happen. */
enum ReturnReason: string {

	case WrongItem       = 'wrong_item';
	case Damaged         = 'damaged';
	case Faulty          = 'faulty';
	case ChangedMind     = 'changed_mind';
	case DeliveryFailed  = 'delivery_failed';
	case DeliveryRefused = 'delivery_refused';
	case FeeRefused      = 'fee_refused';
	case Other           = 'other';

	/** The goods never reached the customer, so a number of days to return them does not apply. */
	public function is_undelivered(): bool {
		return in_array( $this, [ self::DeliveryFailed, self::DeliveryRefused, self::FeeRefused ], true );
	}

	/** Presentation only: how a customer says it, or '' for a reason that only staff can give. */
	public function customer_label(): string {
		return match ( $this ) {
			self::WrongItem   => __( 'I got the wrong item', 'cetech-woocommerce-delivery-engine' ),
			self::Damaged     => __( 'It arrived damaged', 'cetech-woocommerce-delivery-engine' ),
			self::Faulty      => __( 'It does not work', 'cetech-woocommerce-delivery-engine' ),
			self::ChangedMind => __( 'I changed my mind', 'cetech-woocommerce-delivery-engine' ),
			self::Other       => __( 'Another reason', 'cetech-woocommerce-delivery-engine' ),
			default           => '',
		};
	}

	/** Presentation only. */
	public function label(): string {
		return match ( $this ) {
			self::WrongItem       => __( 'Wrong item sent', 'cetech-woocommerce-delivery-engine' ),
			self::Damaged         => __( 'Arrived damaged', 'cetech-woocommerce-delivery-engine' ),
			self::Faulty          => __( 'Does not work', 'cetech-woocommerce-delivery-engine' ),
			self::ChangedMind     => __( 'Customer changed their mind', 'cetech-woocommerce-delivery-engine' ),
			self::DeliveryFailed  => __( 'Could not be delivered', 'cetech-woocommerce-delivery-engine' ),
			self::DeliveryRefused => __( 'Customer refused the delivery', 'cetech-woocommerce-delivery-engine' ),
			self::FeeRefused      => __( 'Customer refused the onward delivery price at the station', 'cetech-woocommerce-delivery-engine' ),
			self::Other           => __( 'Other reason', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
