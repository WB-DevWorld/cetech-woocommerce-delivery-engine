<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\WhatsApp;

use CetechDeliveryEngine\Application\Shipment\DeliveryContact;
use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;

/**
 * The switch, the shop's WhatsApp number and the texts for the order confirmation that customers send
 * themselves. This is a normal WhatsApp link: no WhatsApp Business account and no access key.
 *
 * A text that was never changed is not saved, so it follows the shop's language and later versions.
 */
final class OrderConfirmationSettings {

	public const FLAG   = 'enable_whatsapp_order_confirmation';
	public const OPTION = 'cetech_de_whatsapp_order_confirmation';

	public const HEADING = 'heading';
	public const INTRO   = 'intro';
	public const BUTTON  = 'button';
	public const MESSAGE = 'message';

	/** Text => longest length. */
	public const TEXTS = [
		self::HEADING => 120,
		self::INTRO   => 400,
		self::BUTTON  => 80,
		self::MESSAGE => 1000,
	];

	public function __construct( private readonly FeatureFlags $flags = new FeatureFlags() ) {
	}

	/** Whether customers see anything. Without a number there is nobody to send it to. */
	public function is_ready(): bool {
		return $this->flags->is_enabled( self::FLAG ) && '' !== $this->number();
	}

	/** Digits with country code, as WhatsApp's links need them, or empty. */
	public function number(): string {
		$number = $this->stored()['number'] ?? '';

		return is_string( $number ) && 1 === preg_match( '/\A[1-9][0-9]{7,14}\z/', $number ) ? $number : '';
	}

	public function asks_at_checkout(): bool {
		return false !== ( $this->stored()['checkout'] ?? true );
	}

	/** The text customers see. */
	public function text( string $name ): string {
		$own = $this->own_text( $name );

		return '' === $own ? self::default_text( $name ) : StorefrontLanguage::whatsapp_text( $name, $own );
	}

	/** What staff typed, or empty while the standard text is used. */
	public function own_text( string $name ): string {
		$text = $this->stored()[ $name ] ?? '';

		return is_string( $text ) ? trim( $text ) : '';
	}

	public static function default_text( string $name ): string {
		return match ( $name ) {
			self::HEADING => __( 'Help us start on your order sooner', 'cetech-woocommerce-delivery-engine' ),
			self::INTRO   => __( 'Send this confirmation to our fulfilment team on WhatsApp, so they can start preparing your order sooner.', 'cetech-woocommerce-delivery-engine' ),
			self::BUTTON  => __( 'Send Order Confirmation to Fulfilment via WhatsApp', 'cetech-woocommerce-delivery-engine' ),
			/* translators: Keep the words in {braces} exactly as they are, each on the same line. */
			self::MESSAGE => __( "Hello, I have placed order {order_number}.\nName: {name}\nItems: {items}\nTotal: {total}\nPayment: {payment}\nDelivery: {delivery}", 'cetech-woocommerce-delivery-engine' ),
			default       => '',
		};
	}

	/**
	 * @param array<string, mixed> $texts Text name => what staff typed. The standard text, or nothing, is saved as "not changed".
	 *
	 * @return bool False when the number is not usable. The saved number then stays; the rest is saved.
	 */
	public function save( string $number, bool $at_checkout, array $texts ): bool {
		$number = trim( $number );
		$digits = '' === $number ? '' : DeliveryContact::international_digits( $number, self::shop_calling_code() );
		$usable = '' === $number || '' !== $digits;
		$saved  = [
			'number'   => $usable ? $digits : $this->number(),
			'checkout' => $at_checkout,
		];

		foreach ( self::TEXTS as $name => $longest ) {
			$text = is_string( $texts[ $name ] ?? null ) ? $texts[ $name ] : '';
			$text = self::MESSAGE === $name ? sanitize_textarea_field( $text ) : sanitize_text_field( $text );
			$text = trim( str_replace( "\r", '', $text ) );
			$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $longest ) : substr( $text, 0, $longest );

			if ( '' !== $text && $text !== self::default_text( $name ) ) {
				$saved[ $name ] = $text;
			}
		}

		update_option( self::OPTION, $saved, false );

		return $usable;
	}

	private static function shop_calling_code(): string {
		$countries = function_exists( 'WC' ) ? ( WC()->countries ?? null ) : null;

		if ( ! is_object( $countries ) || ! method_exists( $countries, 'get_base_country' ) ) {
			return '';
		}

		$code = $countries->get_country_calling_code( $countries->get_base_country() );

		return (string) ( is_array( $code ) ? ( $code[0] ?? '' ) : $code );
	}

	/** @return array<string, mixed> */
	private function stored(): array {
		$stored = get_option( self::OPTION, [] );

		return is_array( $stored ) ? $stored : [];
	}
}
