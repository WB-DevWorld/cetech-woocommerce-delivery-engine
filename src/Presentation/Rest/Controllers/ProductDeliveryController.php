<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * `GET /cetech-de/v1/products/{id}/delivery`: whether a product can be sold with delivery or
 * pickup, and which choices a shopper gets (staff read). Drafts are answered too, because the
 * question comes before a product is published.
 */
final class ProductDeliveryController extends DeliverySetupReadController {

	public const ROUTE = '/products/(?P<id>[\d]+)/delivery';

	public const MAX_QUANTITY = 100000;

	public function register_routes(): void {
		$this->register_get( self::ROUTE, [ $this, 'get_item' ], [ $this->authorization, 'staff_read' ], self::id_arg() + self::args() );
	}

	public function get_item( mixed $request ): \WP_REST_Response|\WP_Error {
		try {
			$answer = $this->setup->product(
				self::int_param( $request, 'id', 0 ),
				self::int_param( $request, 'variation_id', 0 ),
				self::place( $request ),
				self::int_param( $request, 'quantity', 1 )
			);
		} catch ( \Throwable ) {
			return RestErrors::unavailable();
		}

		return null === $answer ? RestErrors::product_not_found() : self::respond( self::with_way_back( $answer, $request ) );
	}

	/** @return array<string, array<string, mixed>> */
	private static function args(): array {
		return [
			'variation_id' => [
				'description' => 'A variation of the product. Without it, a variable product is answered for all its variations together, without choices.',
				'type'        => 'integer',
				'minimum'     => 1,
			],
			'quantity'     => [
				'description' => 'Pieces to price. Used only with a place.',
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
				'maximum'     => self::MAX_QUANTITY,
			],
		] + self::shared_args();
	}

	protected function schema_title(): string {
		return 'cetech_de_product_delivery';
	}

	protected function item_schema(): array {
		return RestSchemas::product_delivery();
	}
}
