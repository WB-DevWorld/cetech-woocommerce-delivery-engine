<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

/**
 * The phone number customers may call or message about a delivery or pickup. Empty until the store sets one.
 */
final class ContactNumber {

	public const OPTION_NAME = 'cetech_de_contact_number';

	public const MAX_LENGTH = 40;

	public function get(): string {
		$stored = get_option( self::OPTION_NAME, '' );

		return is_string( $stored ) ? trim( $stored ) : '';
	}

	/**
	 * Saves the number as staff wrote it, or removes it when empty.
	 *
	 * @return bool False when the text is not a phone number. The saved number then stays.
	 */
	public function save( string $raw ): bool {
		$number = trim( sanitize_text_field( $raw ) );

		if ( '' !== $number && ( strlen( $number ) > self::MAX_LENGTH || 1 !== preg_match( '/\A\+?[0-9 ()\/.-]+\z/', $number ) || strlen( (string) preg_replace( '/\D/', '', $number ) ) < 6 ) ) {
			return false;
		}

		update_option( self::OPTION_NAME, $number, false );

		return true;
	}
}
