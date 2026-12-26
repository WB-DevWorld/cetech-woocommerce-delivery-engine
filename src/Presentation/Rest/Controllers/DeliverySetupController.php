<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * `GET /cetech-de/v1/delivery-setup`: the shop's default delivery setup, and what it offers
 * in a country or place (staff read).
 */
final class DeliverySetupController extends DeliverySetupReadController {

	public const ROUTE = '/delivery-setup';

	public function register_routes(): void {
		$this->register_get( self::ROUTE, [ $this, 'get_item' ], [ $this->authorization, 'staff_read' ], self::shared_args() );
	}

	public function get_item( mixed $request ): \WP_REST_Response|\WP_Error {
		try {
			return self::respond( self::with_way_back( $this->setup->shop( self::place( $request ) ), $request ) );
		} catch ( \Throwable ) {
			return RestErrors::unavailable();
		}
	}

	protected function schema_title(): string {
		return 'cetech_de_delivery_setup';
	}

	protected function item_schema(): array {
		return RestSchemas::delivery_setup();
	}
}
