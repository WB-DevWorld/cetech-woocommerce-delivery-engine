<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationMessage;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationSettings;

/** The rows on the Settings screen for the order confirmation that customers send on WhatsApp. */
final class OrderConfirmationSettingsRows {

	private const NUMBER   = 'whatsapp_order_number';
	private const CHECKOUT = 'whatsapp_order_checkout';
	private const TEXT     = 'whatsapp_order_';

	public function __construct( private readonly OrderConfirmationSettings $settings = new OrderConfirmationSettings() ) {
	}

	public function render(): void {
		$number = $this->settings->number();

		echo '<tr><th scope="row"><label for="' . esc_attr( self::NUMBER ) . '">' . esc_html__( 'WhatsApp number for order confirmations', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		printf(
			'<input type="tel" class="regular-text" id="%1$s" name="%1$s" value="%2$s" maxlength="40" aria-describedby="%1$s-help" />',
			esc_attr( self::NUMBER ),
			esc_attr( '' === $number ? '' : '+' . $number )
		);
		echo '<p class="description" id="' . esc_attr( self::NUMBER ) . '-help">';
		if ( '' === $number ) {
			echo '<strong>' . esc_html__( 'Customers see nothing until you enter a number.', 'cetech-woocommerce-delivery-engine' ) . '</strong> ';
		} else {
			echo '<a href="' . esc_url( 'https://wa.me/' . $number ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open this number in WhatsApp to check it.', 'cetech-woocommerce-delivery-engine' ) . '</a> ';
		}
		echo esc_html__( 'With the country code, such as +233 20 000 0000. It must be a number that your team reads in WhatsApp.', 'cetech-woocommerce-delivery-engine' ) . '</p></td></tr>';

		AdminFormHelper::checkbox_field(
			self::CHECKOUT,
			__( 'Text field at checkout for that message', 'cetech-woocommerce-delivery-engine' ),
			$this->settings->asks_at_checkout(),
			__( 'Customers can write something for your team before they place the order. It is saved with the order as the customer’s note and added to the WhatsApp message.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminFormHelper::text_field( self::TEXT . OrderConfirmationSettings::HEADING, __( 'Title above the message', 'cetech-woocommerce-delivery-engine' ), $this->shown( OrderConfirmationSettings::HEADING ) );
		AdminFormHelper::textarea_field( self::TEXT . OrderConfirmationSettings::INTRO, __( 'Text above the message', 'cetech-woocommerce-delivery-engine' ), $this->shown( OrderConfirmationSettings::INTRO ), 2 );
		AdminFormHelper::text_field( self::TEXT . OrderConfirmationSettings::BUTTON, __( 'Text on the WhatsApp button', 'cetech-woocommerce-delivery-engine' ), $this->shown( OrderConfirmationSettings::BUTTON ) );
		AdminFormHelper::textarea_field(
			self::TEXT . OrderConfirmationSettings::MESSAGE,
			__( 'WhatsApp message', 'cetech-woocommerce-delivery-engine' ),
			$this->shown( OrderConfirmationSettings::MESSAGE ),
			7,
			sprintf(
				/* translators: %s: list of words in braces, such as {order_number} */
				__( 'These words are replaced with the details of the order: %s. A line without details is left out. Empty any text to get the standard one back.', 'cetech-woocommerce-delivery-engine' ),
				implode( ', ', OrderConfirmationMessage::PLACEHOLDERS )
			)
		);
	}

	/**
	 * @param array<string, mixed> $post The submitted form, without slashes.
	 *
	 * @return string What was not saved, or empty.
	 */
	public function save( array $post ): string {
		if ( ! isset( $post[ self::NUMBER ] ) || ! is_string( $post[ self::NUMBER ] ) ) {
			return '';
		}

		$texts = [];

		foreach ( array_keys( OrderConfirmationSettings::TEXTS ) as $name ) {
			$texts[ $name ] = $post[ self::TEXT . $name ] ?? '';
		}

		return $this->settings->save( $post[ self::NUMBER ], isset( $post[ self::CHECKOUT ] ), $texts )
			? ''
			: __( 'The WhatsApp number was not saved. Enter one number with its country code, such as +233 20 000 0000.', 'cetech-woocommerce-delivery-engine' );
	}

	private function shown( string $name ): string {
		$own = $this->settings->own_text( $name );

		return '' === $own ? OrderConfirmationSettings::default_text( $name ) : $own;
	}
}
