<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use WC_Order;

/**
 * Where one order goes and how to reach the customer, for staff who deliver it.
 *
 * Read from the WooCommerce order each time and never stored by the plugin, so erasing the order's
 * personal data in WooCommerce also empties it here. Staff screens only.
 */
final class DeliveryContact {

	/** Longest and shortest international numbers (E.164), country code included. */
	private const MIN_DIGITS = 8;
	private const MAX_DIGITS = 15;

	/**
	 * @param list<string> $address_lines Recipient first, as WooCommerce formats the address.
	 * @param string       $phone         As the customer wrote it.
	 * @param string       $phone_digits  With country code and without "+", or empty when that is not certain.
	 */
	private function __construct(
		public readonly array $address_lines,
		public readonly string $phone,
		private readonly string $phone_digits,
		public readonly string $customer_note
	) {
	}

	public static function from_order( WC_Order $order ): self {
		$shipping = self::lines( (string) $order->get_formatted_shipping_address() );
		$own      = [] !== $shipping;
		$phone    = $own && method_exists( $order, 'get_shipping_phone' ) ? trim( (string) $order->get_shipping_phone() ) : '';
		$country  = $own ? (string) $order->get_shipping_country() : '';

		if ( '' === $phone ) {
			$phone   = trim( (string) $order->get_billing_phone() );
			$country = (string) $order->get_billing_country();
		}

		return new self(
			$own ? $shipping : self::lines( (string) $order->get_formatted_billing_address() ),
			$phone,
			self::international_digits( self::first_number( $phone ), self::calling_code( $country ) ),
			trim( (string) $order->get_customer_note() )
		);
	}

	/** A link that starts a call, or an empty string without a usable number. */
	public function call_url(): string {
		if ( '' !== $this->phone_digits ) {
			return 'tel:+' . $this->phone_digits;
		}

		$number = self::first_number( $this->phone );
		$digits = self::is_plain_number( $number ) ? (string) preg_replace( '/\D/', '', $number ) : '';

		return strlen( $digits ) < 3 || strlen( $digits ) > self::MAX_DIGITS ? '' : 'tel:' . $digits;
	}

	/**
	 * A link that opens a WhatsApp chat with the message typed in, not sent. Empty when the country
	 * code is not certain, because the chat could then open with a stranger.
	 */
	public function whatsapp_url( string $message ): string {
		return '' === $this->phone_digits ? '' : 'https://wa.me/' . $this->phone_digits . '?text=' . rawurlencode( $message );
	}

	/**
	 * "024 412 3456" with code "233" and "+233 24 412 3456" both give "233244123456".
	 */
	public static function international_digits( string $phone, string $calling_code ): string {
		if ( ! self::is_plain_number( $phone ) ) {
			return '';
		}

		$digits = (string) preg_replace( '/\D/', '', $phone );
		$code   = (string) preg_replace( '/\D/', '', $calling_code );

		if ( str_starts_with( ltrim( $phone ), '+' ) ) {
			$number = $digits;
		} elseif ( str_starts_with( $digits, '00' ) ) {
			$number = substr( $digits, 2 );
		} elseif ( '' === $code || '' === $digits ) {
			return '';
		} elseif ( str_starts_with( $digits, $code ) && strlen( $digits ) >= strlen( $code ) + self::MIN_DIGITS ) {
			$number = $digits;
		} else {
			$number = $code . ( str_starts_with( $digits, '0' ) ? substr( $digits, 1 ) : $digits );
		}

		// "+233 (0)24..." keeps the local zero after the country code.
		if ( '' !== $code && str_starts_with( $number, $code . '0' ) ) {
			$number = $code . substr( $number, strlen( $code ) + 1 );
		}

		$length = strlen( $number );

		return $length < self::MIN_DIGITS || $length > self::MAX_DIGITS || str_starts_with( $number, '0' ) ? '' : $number;
	}

	/** Customers write "024 412 3456 / 020 123 4567"; the buttons use the first one. */
	private static function first_number( string $phone ): string {
		return trim( (string) preg_split( '/[\/,;]/', $phone, 2 )[0] );
	}

	/** An extension or a second number would make the digits of both run together. */
	private static function is_plain_number( string $phone ): bool {
		return 1 === preg_match( '/\A\s*\+?[0-9 ()\x{00A0}.-]+\z/u', $phone );
	}

	private static function calling_code( string $country ): string {
		if ( '' === $country || ! function_exists( 'WC' ) ) {
			return '';
		}

		$countries = WC()->countries ?? null;

		if ( ! is_object( $countries ) || ! method_exists( $countries, 'get_country_calling_code' ) ) {
			return '';
		}

		$code = $countries->get_country_calling_code( $country );

		return (string) ( is_array( $code ) ? ( $code[0] ?? '' ) : $code );
	}

	/**
	 * @return list<string>
	 */
	private static function lines( string $formatted ): array {
		$lines = preg_split( '/<br\s*\/?>|\R/i', $formatted );
		$clean = array_map(
			static fn ( string $line ): string => trim( html_entity_decode( strip_tags( $line ), ENT_QUOTES, 'UTF-8' ) ),
			is_array( $lines ) ? $lines : []
		);

		return array_values( array_filter( $clean, static fn ( string $line ): bool => '' !== $line ) );
	}
}
