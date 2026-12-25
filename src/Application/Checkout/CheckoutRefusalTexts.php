<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Checkout;

/** What staff read about a refused checkout, in Needs Attention and in the email. */
final class CheckoutRefusalTexts {

	private function __construct() {
	}

	/** @return array{0: string, 1: string} What happened, and what to do about it. */
	public static function wording( string $reason ): array {
		return match ( $reason ) {
			'checkout_suspended' => [
				__( 'Customers tried to order while checkout was paused', 'cetech-woocommerce-delivery-engine' ),
				__( 'Somebody paused checkout. If the pause is no longer needed, end it.', 'cetech-woocommerce-delivery-engine' ),
			],
			'checkout_revalidation_required' => [
				__( 'A delivery choice did not pass the last check', 'cetech-woocommerce-delivery-engine' ),
				__( 'Once or twice can happen when settings change while a customer is ordering. If the number keeps growing, check the delivery options and charges you changed last.', 'cetech-woocommerce-delivery-engine' ),
			],
			CheckoutRefusalAlerts::PICKUP_DAY_FAILED => [
				__( 'A collection day could not be reserved', 'cetech-woocommerce-delivery-engine' ),
				__( 'This is a technical fault, not a full day. Pass it on to technical support.', 'cetech-woocommerce-delivery-engine' ),
			],
			default => [
				__( 'The plugin could not finish its last check', 'cetech-woocommerce-delivery-engine' ),
				__( 'This is a technical fault and can stop every delivery order. Pass it on to technical support now.', 'cetech-woocommerce-delivery-engine' ),
			],
		};
	}

	/** In the shop's own time zone and date format. */
	public static function moment( int $timestamp ): string {
		$format = trim( get_option( 'date_format', 'j F Y' ) . ' ' . get_option( 'time_format', 'H:i' ) );

		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $timestamp ) : gmdate( $format, $timestamp );
	}
}
