<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\WhatsApp;

use WC_Order;

/**
 * What the customer wrote at checkout for the order confirmation.
 *
 * It is added to WooCommerce's order note, which staff, riders and emails already show. WooCommerce's
 * privacy tools leave that note alone, so the text is also remembered here: that way it can be exported,
 * and taken out of the note again, without touching what WooCommerce asked for itself.
 */
final class OrderConfirmationNote {

	public const META_KEY = '_cetech_de_whatsapp_note';

	/** The caller saves the order. */
	public static function add( WC_Order $order, string $note ): void {
		$own = trim( (string) $order->get_customer_note() );

		if ( ! str_contains( $own, $note ) ) {
			$order->set_customer_note( '' === $own ? $note : $own . "\n\n" . $note );
		}

		$order->update_meta_data( self::META_KEY, $note );
	}

	public static function read( WC_Order $order ): string {
		$note = $order->get_meta( self::META_KEY );

		return is_string( $note ) ? $note : '';
	}

	/** Saves the order when there was something to remove. */
	public static function erase( WC_Order $order ): void {
		$note = self::read( $order );

		if ( '' === $note ) {
			return;
		}

		$order->set_customer_note( trim( str_replace( $note, '', (string) $order->get_customer_note() ) ) );
		$order->delete_meta_data( self::META_KEY );
		$order->save();
	}
}
