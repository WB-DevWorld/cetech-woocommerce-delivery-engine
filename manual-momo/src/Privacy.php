<?php

declare(strict_types=1);

namespace CetechManualMomo;

/** Joins WordPress's own export and removal of personal data, through WooCommerce's part for orders. */
final class Privacy {

	public static function hooks(): void {
		add_filter( 'woocommerce_privacy_export_order_personal_data', [ self::class, 'export' ], 10, 2 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', [ self::class, 'remove' ] );
	}

	/**
	 * @param array<int, array{name: string, value: string}> $data
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function export( array $data, \WC_Order $order ): array {
		$payment = Payments::get( $order->get_id() );
		if ( null === $payment ) {
			return $data;
		}
		$values = [
			__( 'MoMo number that paid', 'cetech-manual-momo' ) => $payment['payer_number'],
			__( 'WhatsApp number for the payment', 'cetech-manual-momo' ) => $payment['whatsapp'],
			__( 'MoMo transaction ID', 'cetech-manual-momo' )   => $payment['transaction_id'],
			__( 'Picture of the payment', 'cetech-manual-momo' ) => '' === $payment['picture_type'] ? '' : __( 'Kept until 90 days after the decision. Ask the shop for a copy.', 'cetech-manual-momo' ),
		];
		foreach ( array_filter( $values ) as $name => $value ) {
			$data[] = [
				'name'  => $name,
				'value' => $value,
			];
		}

		return $data;
	}

	public static function remove( \WC_Order $order ): void {
		Payments::anonymize( $order->get_id() );
	}
}
