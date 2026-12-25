<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Checkout;

/** The email addresses that hear about refused checkouts. Empty until staff enter one. */
final class RefusedCheckoutReceivers {

	public const OPTION = 'cetech_de_refused_checkout_email_receivers';

	public const MAX = 5;

	/** @return list<string> */
	public function all(): array {
		$stored = get_option( self::OPTION, [] );

		return is_array( $stored ) ? array_values( array_filter( $stored, static fn ( mixed $address ): bool => is_string( $address ) && '' !== $address ) ) : [];
	}

	/**
	 * Saves addresses separated by commas, semicolons or spaces, or removes them when empty.
	 *
	 * @return bool False when one is not an email address, or there are too many. The saved ones then stay.
	 */
	public function save( string $raw ): bool {
		$addresses = [];

		foreach ( preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $address ) {
			if ( false === is_email( $address ) ) {
				return false;
			}

			$addresses[ strtolower( $address ) ] = $address;
		}

		if ( count( $addresses ) > self::MAX ) {
			return false;
		}

		update_option( self::OPTION, array_values( $addresses ), false );

		return true;
	}
}
