<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\FeeAfterOrder;

use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangementRefused as Refused;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeStatus;

/** The words staff read about a delivery fee. */
final class FeeStatusText {

	private function __construct() {
	}

	public static function label( FeeArrangement $arrangement ): string {
		if ( $arrangement->has_ended( time() ) ) {
			return __( 'Offer ended without an answer', 'cetech-woocommerce-delivery-engine' );
		}

		return match ( $arrangement->status ) {
			FeeStatus::WaitingForOffer => __( 'Waiting for a fee from you', 'cetech-woocommerce-delivery-engine' ),
			FeeStatus::Offered         => __( 'Waiting for the customer', 'cetech-woocommerce-delivery-engine' ),
			FeeStatus::Accepted        => __( 'Accepted, not paid yet', 'cetech-woocommerce-delivery-engine' ),
			FeeStatus::Settled         => __( 'Agreed, the delivery can go out', 'cetech-woocommerce-delivery-engine' ),
			FeeStatus::Collecting      => __( 'The customer collects', 'cetech-woocommerce-delivery-engine' ),
			FeeStatus::Declined        => __( 'The customer wants neither', 'cetech-woocommerce-delivery-engine' ),
			FeeStatus::Closed          => __( 'Closed with the order', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	public static function event( string $event ): string {
		return match ( $event ) {
			'started'              => __( 'Ordered without a delivery fee', 'cetech-woocommerce-delivery-engine' ),
			'offered'              => __( 'Fee sent', 'cetech-woocommerce-delivery-engine' ),
			'accepted'             => __( 'Accepted', 'cetech-woocommerce-delivery-engine' ),
			'settled'              => __( 'Settled', 'cetech-woocommerce-delivery-engine' ),
			'acceptance_withdrawn' => __( 'Fee order cancelled before it was paid', 'cetech-woocommerce-delivery-engine' ),
			'collecting'           => __( 'Collects instead', 'cetech-woocommerce-delivery-engine' ),
			'declined'             => __( 'Wants neither', 'cetech-woocommerce-delivery-engine' ),
			'closed'               => __( 'Closed', 'cetech-woocommerce-delivery-engine' ),
			default                => $event,
		};
	}

	public static function by( string $by ): string {
		if ( FeeArrangement::BY_CUSTOMER === $by ) {
			return __( 'Customer', 'cetech-woocommerce-delivery-engine' );
		}

		if ( 'woocommerce' === $by ) {
			return __( 'WooCommerce', 'cetech-woocommerce-delivery-engine' );
		}

		$user = str_starts_with( $by, 'user:' ) ? get_userdata( (int) substr( $by, 5 ) ) : false;

		return $user ? $user->display_name : __( 'Staff', 'cetech-woocommerce-delivery-engine' );
	}

	public static function refusal( string $reason ): string {
		return match ( $reason ) {
			Refused::BAD_AMOUNT   => __( 'Enter the fee as a number, such as 45.00. Use 0 when this delivery is free.', 'cetech-woocommerce-delivery-engine' ),
			Refused::NO_PLACE     => __( 'Choose a Pickup Location.', 'cetech-woocommerce-delivery-engine' ),
			Refused::ALREADY_PAID => __( 'The delivery fee is paid, or its payment is on the way. Cancel or refund the delivery fee order first.', 'cetech-woocommerce-delivery-engine' ),
			Refused::NOT_ALLOWED  => __( 'That is not possible while the order has its present status.', 'cetech-woocommerce-delivery-engine' ),
			Refused::WRONG_STEP, Refused::OFFER_CHANGED => __( 'The customer or a colleague was faster: this order has changed. Look at its present state below.', 'cetech-woocommerce-delivery-engine' ),
			Refused::NOT_FOUND    => __( 'This order has no delivery fee to agree.', 'cetech-woocommerce-delivery-engine' ),
			default               => __( 'Nothing was saved. Please try again in a minute.', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
