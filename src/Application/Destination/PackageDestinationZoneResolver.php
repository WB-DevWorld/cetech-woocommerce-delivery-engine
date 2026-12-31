<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Destination;

use CetechDeliveryEngine\Domain\Enum\CanonicalResolutionContext;

/**
 * Resolves destination zone IDs from a WooCommerce shipping package destination.
 */
final class PackageDestinationZoneResolver implements PackageDestinationZoneResolverInterface {

	public function __construct(
		private DestinationZoneMatcher $zone_matcher,
		private ?CheckoutRegionMap $regions = null
	) {
	}

	/**
	 * @param array<string, mixed> $destination WooCommerce package destination.
	 */
	public function resolve_zone_id( array $destination ): ?int {
		$ids = $this->resolve_zone_ids( $destination );

		return $ids[0] ?? null;
	}

	/**
	 * @param array<string, mixed> $destination WooCommerce package destination.
	 *
	 * @return list<int>
	 */
	public function resolve_zone_ids( array $destination ): array {
		$destination = $this->regions?->translate( $destination ) ?? $destination;

		$zones = $this->zone_matcher->match_all(
			(string) ( $destination['country'] ?? '' ),
			(string) ( $destination['state'] ?? '' ),
			(string) ( $destination['city'] ?? '' ),
			(string) ( $destination['postcode'] ?? '' ),
			[
				'canonical_location_key' => (string) ( $destination['canonical_location_key'] ?? '' ),
				'area'                   => (string) ( $destination['area'] ?? '' ),
				'area_key'               => (string) ( $destination['area_key'] ?? '' ),
				'state'                  => (string) ( $destination['state'] ?? '' ),
				'state_label'            => (string) ( $destination['state_label'] ?? $destination['state'] ?? '' ),
				'resolution_context'     => (string) ( $destination['resolution_context'] ?? CanonicalResolutionContext::WooCommerceDestination->value ),
			]
		);

		$ids = [];

		foreach ( $zones as $zone ) {
			$zone_id = (int) ( $zone['id'] ?? 0 );

			if ( $zone_id > 0 ) {
				$ids[] = $zone_id;
			}
		}

		return $ids;
	}
}
