<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Support;

/**
 * Decides whether a storefront request came from the shop's own pages.
 *
 * A valid nonce always passes. A page cache can serve a guest a page whose nonce has already
 * expired, and refreshing brings back the same page, so a guest also passes when the browser says
 * the request was sent from this site. Guests all share one nonce that anyone can read off a public
 * page, so nothing is lost. A signed-in customer always needs a valid nonce.
 *
 * Only for endpoints that read, or that keep the guest's own delivery location in their session.
 */
final class StorefrontRequestCheck {

	public static function passes( string $nonce, string $action ): bool {
		if ( '' !== $nonce && wp_verify_nonce( $nonce, $action ) ) {
			return true;
		}

		return function_exists( 'is_user_logged_in' ) && ! is_user_logged_in() && self::sent_from_this_site();
	}

	/** Browsers send Origin with every POST, and a page can't change it. */
	private static function sent_from_this_site(): bool {
		$origin = self::host( $_SERVER['HTTP_ORIGIN'] ?? null );
		if ( null === $origin ) {
			return false;
		}

		$request = $_SERVER['HTTP_HOST'] ?? null;
		$own     = [
			self::host( is_string( $request ) ? '//' . $request : null ),
			// A proxy in front of the shop may change the Host header.
			function_exists( 'admin_url' ) ? self::host( admin_url( 'admin-ajax.php' ) ) : null,
		];

		return in_array( $origin, $own, true );
	}

	/** Host and any non-default port, in lower case. */
	private static function host( mixed $url ): ?string {
		$parts = is_string( $url ) ? parse_url( $url ) : false;
		if ( ! is_array( $parts ) || '' === ( $parts['host'] ?? '' ) ) {
			return null;
		}

		$port = $parts['port'] ?? null;

		return strtolower( $parts['host'] ) . ( null === $port || in_array( $port, [ 80, 443 ], true ) ? '' : ':' . $port );
	}
}
