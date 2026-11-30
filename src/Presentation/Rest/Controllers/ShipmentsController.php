<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Application\Api\ApiRequestError;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentChangeRequest;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentReadModel;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * `GET /cetech-de/v1/shipments` (changed-since list with a keyset cursor) and
 * `GET /cetech-de/v1/shipments/{id}` (staff read).
 */
final class ShipmentsController extends RestReadController {

	public const COLLECTION_ROUTE = '/shipments';

	public const ITEM_ROUTE = '/shipments/(?P<id>[\d]+)';

	public function __construct( RestAuthorization $authorization, private readonly ShipmentReadModel $shipments ) {
		parent::__construct( $authorization );
	}

	public function register_routes(): void {
		$this->register_get(
			self::COLLECTION_ROUTE,
			[ $this, 'get_items' ],
			[ $this->authorization, 'staff_read' ],
			array_merge(
				[
					'changed_since' => [
						'description' => 'RFC 3339 date-time with an offset. Only shipments whose updated_at is at or after it (inclusive).',
						'type'        => 'string',
					],
					'cursor'        => [
						'description' => 'The next_cursor of the previous page. Not combined with page above 1.',
						'type'        => 'string',
					],
				],
				self::paging_args( ShipmentChangeRequest::DEFAULT_PER_PAGE, ShipmentChangeRequest::MAX_PER_PAGE )
			)
		);
		$this->register_get( self::ITEM_ROUTE, [ $this, 'get_item' ], [ $this->authorization, 'staff_read' ], self::id_arg() );
	}

	public function get_items( mixed $request ): \WP_REST_Response|\WP_Error {
		try {
			$query = ShipmentChangeRequest::from_input(
				self::string_param( $request, 'changed_since' ),
				self::string_param( $request, 'cursor' ),
				self::int_param( $request, 'page', 1 ),
				self::int_param( $request, 'per_page', ShipmentChangeRequest::DEFAULT_PER_PAGE )
			);
		} catch ( ApiRequestError $error ) {
			return RestErrors::invalid( $error );
		}
		try {
			$page = $this->shipments->changes( $query );
		} catch ( \Throwable ) {
			return RestErrors::unavailable();
		}

		return self::respond_page(
			[
				'shipments'   => $page->items,
				'next_cursor' => $page->next_cursor,
			],
			$page
		);
	}

	public function get_item( mixed $request ): \WP_REST_Response|\WP_Error {
		try {
			$shipment = $this->shipments->get( self::int_param( $request, 'id', 0 ) );
		} catch ( \Throwable ) {
			return RestErrors::unavailable();
		}

		return null === $shipment ? RestErrors::shipment_not_found() : self::respond( $shipment );
	}

	protected function schema_title(): string {
		return 'cetech_de_shipment';
	}

	protected function item_schema(): array {
		return RestSchemas::shipment();
	}
}
