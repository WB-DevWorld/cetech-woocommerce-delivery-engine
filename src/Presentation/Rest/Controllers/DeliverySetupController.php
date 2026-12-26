<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliverySetupReadModel;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * `GET /cetech-de/v1/delivery-setup`: the shop's default delivery setup (staff read).
 */
final class DeliverySetupController extends RestReadController {

	public const ROUTE = '/delivery-setup';

	public function __construct( RestAuthorization $authorization, private readonly DeliverySetupReadModel $setup ) {
		parent::__construct( $authorization );
	}

	public function register_routes(): void {
		$this->register_get( self::ROUTE, [ $this, 'get_item' ], [ $this->authorization, 'staff_read' ] );
	}

	public function get_item( mixed $request ): \WP_REST_Response|\WP_Error {
		unset( $request );
		try {
			return self::respond( $this->setup->shop() );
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
