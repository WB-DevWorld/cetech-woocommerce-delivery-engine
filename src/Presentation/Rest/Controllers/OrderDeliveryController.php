<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Application\Api\OrderDelivery\OrderDeliveryBlockReader;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * `GET /cetech-de/v1/orders/{id}/delivery`: the order delivery block (staff read).
 */
final class OrderDeliveryController extends RestReadController {

	public const ROUTE = '/orders/(?P<id>[\d]+)/delivery';

	public function __construct( RestAuthorization $authorization, private readonly OrderDeliveryBlockReader $reader ) {
		parent::__construct( $authorization );
	}

	public function register_routes(): void {
		$this->register_get( self::ROUTE, [ $this, 'get_item' ], [ $this->authorization, 'staff_read' ], self::id_arg() );
	}

	public function get_item( mixed $request ): \WP_REST_Response|\WP_Error {
		try {
			$block = $this->reader->for_order_id( self::int_param( $request, 'id', 0 ) );
		} catch ( \Throwable ) {
			return RestErrors::unavailable();
		}

		return null === $block ? RestErrors::order_not_found() : self::respond( $block );
	}

	protected function schema_title(): string {
		return 'cetech_de_order_delivery';
	}

	protected function item_schema(): array {
		return RestSchemas::delivery_block();
	}
}
