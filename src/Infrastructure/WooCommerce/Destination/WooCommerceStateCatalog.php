<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\WooCommerce\Destination;

use CetechDeliveryEngine\Application\Destination\WooCommerceStateCatalogInterface;
use CetechDeliveryEngine\Domain\CustomerContext\WooCommerceRegions;

/**
 * Reads WooCommerce country state lists, always the real regions. Does not rewrite Delivery Area data.
 */
final class WooCommerceStateCatalog implements WooCommerceStateCatalogInterface {

	public function states_for_country( string $country_code ): array {
		$normalized = [];

		foreach ( WooCommerceRegions::native( $country_code ) as $code => $label ) {
			$code  = trim( (string) $code );
			$label = trim( (string) $label );

			if ( '' === $code ) {
				continue;
			}

			$normalized[ $code ] = $label;
		}

		return $normalized;
	}
}
