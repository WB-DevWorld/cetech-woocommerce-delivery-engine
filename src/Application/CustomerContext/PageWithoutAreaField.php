<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CustomerContext;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Selector\VariationDeliveryOptionsEndpoint;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;

/**
 * A page that a page cache or a browser kept from before the area field existed. Its shopper can't
 * give an area, so asking for one would stop the sale. For them the rule of that page still holds.
 */
final class PageWithoutAreaField {

	private static bool $noted = false;

	/** For requests that carry the place in another form than fields of a page. */
	public static function note( bool $without ): void {
		self::$noted = $without;
	}

	/** A page with the field always sends it, also when it is empty. */
	public static function sent(): bool {
		// phpcs:disable WordPress.Security.NonceVerification -- Only looks which fields came along; the readers check the nonce.
		if ( self::$noted ) {
			return true;
		}
		if ( isset( $_POST[ CartDeliverySelectionCapture::POST_MATCHING_CITY ] ) ) {
			return ! isset( $_POST[ CartDeliverySelectionCapture::POST_MATCHING_AREA ] );
		}

		return in_array( $_REQUEST['action'] ?? '', [ MatchingLocationOptionsEndpoint::ACTION, VariationDeliveryOptionsEndpoint::ACTION, EmbedNames::OPTIONS_ACTION ], true )
			&& isset( $_REQUEST['city'] )
			&& ! isset( $_REQUEST['area'] );
		// phpcs:enable
	}
}
