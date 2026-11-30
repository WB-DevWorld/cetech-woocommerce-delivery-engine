<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Application\Api\ApiRequestError;
use CetechDeliveryEngine\Application\Api\DeliveryOptions\DeliveryOptionsReadModel;
use CetechDeliveryEngine\Presentation\Rest\RestApi;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * `GET /cetech-de/v1/delivery-options`: the public Delivery Options, label and description only.
 * No account needed; rate-limited per client address.
 */
final class DeliveryOptionsController extends RestReadController {

	public const ROUTE = '/delivery-options';

	public function __construct( RestAuthorization $authorization, private readonly DeliveryOptionsReadModel $options ) {
		parent::__construct( $authorization );
	}

	public function register_routes(): void {
		$this->register_get(
			self::ROUTE,
			[ $this, 'get_items' ],
			$this->authorization->public_permission( RestApi::NAMESPACE . self::ROUTE ),
			self::paging_args( DeliveryOptionsReadModel::DEFAULT_PER_PAGE, DeliveryOptionsReadModel::MAX_PER_PAGE )
		);
	}

	public function get_items( mixed $request ): \WP_REST_Response|\WP_Error {
		$page     = self::int_param( $request, 'page', 1 );
		$per_page = self::int_param( $request, 'per_page', DeliveryOptionsReadModel::DEFAULT_PER_PAGE );
		if ( $page < 1 || $per_page < 1 || $per_page > DeliveryOptionsReadModel::MAX_PER_PAGE ) {
			return RestErrors::invalid( new ApiRequestError( ApiRequestError::INVALID_PAGING ) );
		}
		try {
			$result = $this->options->page( $page, $per_page );
		} catch ( \Throwable ) {
			return RestErrors::unavailable();
		}

		return self::respond_page( [ 'delivery_options' => $result->items ], $result );
	}

	protected function schema_title(): string {
		return 'cetech_de_delivery_option';
	}

	protected function item_schema(): array {
		return RestSchemas::delivery_option();
	}
}
