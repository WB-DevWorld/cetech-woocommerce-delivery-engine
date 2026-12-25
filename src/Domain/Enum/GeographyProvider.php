<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Enum;

enum GeographyProvider: string {

	case WooCommerce = 'woocommerce';
	case GeoNames = 'geonames';
	/** CETECH's open place list, https://github.com/WB-DevWorld/cetech-open-places. */
	case CetechPlaces = 'cetech_places';
}
