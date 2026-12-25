<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\WhatsApp;

use WC_Order;

/**
 * Whether the customer asked for WhatsApp messages about one order. No record means no.
 *
 * The answer holds for the phone number that was on the order then. The number is not copied:
 * a keyed fingerprint shows whether it changed, and after a change the customer must agree again.
 */
final class WhatsAppConsent {

	public const META_KEY = '_cetech_de_whatsapp_consent';

	/** Raise this when the text beside the button changes, so a record says what was agreed to. */
	public const WORDING = 1;

	public static function given( WC_Order $order ): bool {
		$record = $order->get_meta( self::META_KEY );
		$phone  = self::fingerprint( $order );

		return is_array( $record ) && true === ( $record['agreed'] ?? null ) && '' !== $phone && hash_equals( $phone, (string) ( $record['phone'] ?? '' ) );
	}

	public static function record( WC_Order $order, bool $agreed ): void {
		$order->update_meta_data(
			self::META_KEY,
			[
				'agreed'  => $agreed,
				'at'      => gmdate( 'Y-m-d H:i:s' ),
				'wording' => self::WORDING,
				'phone'   => self::fingerprint( $order ),
			]
		);
		$order->save();
	}

	/** The order's phone number with its country code, as WhatsApp needs it, or empty. */
	public static function phone( WC_Order $order ): string {
		$raw    = trim( $order->get_billing_phone() );
		$digits = (string) preg_replace( '/\D/', '', $raw );

		if ( str_starts_with( $raw, '+' ) ) {
			$number = $digits;
		} elseif ( str_starts_with( $digits, '00' ) ) {
			$number = substr( $digits, 2 );
		} else {
			$code = self::country_code( $order->get_billing_country() );

			if ( '' === $code || '' === $digits ) {
				return '';
			}

			$number = str_starts_with( $digits, $code ) && strlen( $digits ) >= strlen( $code ) + 9
				? $digits
				: $code . ltrim( $digits, '0' );
		}

		return 1 === preg_match( '/\A[1-9][0-9]{9,14}\z/', $number ) ? '+' . $number : '';
	}

	private static function country_code( string $country ): string {
		$countries = '' !== $country && function_exists( 'WC' ) ? ( WC()->countries ?? null ) : null;
		$code      = is_object( $countries ) ? $countries->get_country_calling_code( $country ) : '';

		return (string) preg_replace( '/\D/', '', (string) ( is_array( $code ) ? reset( $code ) : $code ) );
	}

	private static function fingerprint( WC_Order $order ): string {
		$phone = self::phone( $order );

		return '' === $phone ? '' : hash_hmac( 'sha256', 'cetech-de/whatsapp-consent/v1|' . $phone, wp_salt( 'auth' ) );
	}
}
