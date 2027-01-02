<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Application\ProductFees\ProductFeesImport;
use CetechDeliveryEngine\Presentation\Rest\RestApi;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * `GET /cetech-de/v1/product-fees/read?sku=` and `POST /cetech-de/v1/product-fees`: delivery, import duty
 * and customs fee of products, per country.
 *
 * The write replaces what a product had, so repeating it is harmless and it needs no
 * `Idempotency-Key`.
 */
final class ProductFeesController extends RestReadController {

	public const WRITE_ROUTE = '/product-fees';

	public const READ_ROUTE = '/product-fees/read';

	public const MAX_PRODUCTS = 100;

	public function __construct( RestAuthorization $authorization, private readonly ProductFeesImport $fees ) {
		parent::__construct( $authorization );
	}

	public function register_routes(): void {
		$this->register(
			RestApi::CREATABLE,
			self::WRITE_ROUTE,
			[ $this, 'take' ],
			[ $this->authorization, 'product_fees_write' ],
			static fn (): array => [ '$schema' => RestSchemas::DRAFT, 'title' => 'cetech_de_product_fees_result' ] + RestSchemas::product_fees_result(),
			self::write_args()
		);
		$this->register_get(
			self::READ_ROUTE,
			[ $this, 'read' ],
			[ $this->authorization, 'product_fees_write' ],
			[ 'sku' => [ 'description' => 'The SKU of a product or a variation.', 'type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'required' => true ] ]
		);
	}

	public function take( mixed $request ): \WP_REST_Response|\WP_Error {
		$currency = self::string_param( $request, 'currency' ) ?? '';
		$products = $request instanceof \WP_REST_Request ? $request->get_param( 'products' ) : null;

		if ( ! ProductFeesImport::takes_currency( $currency ) ) {
			return RestErrors::currency_not_taken();
		}

		try {
			return self::respond( $this->fees->take( $currency, is_array( $products ) ? $products : [], $request instanceof \WP_REST_Request && true === $request->get_param( 'dry_run' ) ) );
		} catch ( \Throwable ) {
			return RestErrors::write_failed();
		}
	}

	public function read( mixed $request ): \WP_REST_Response|\WP_Error {
		$answer = $this->fees->read( self::string_param( $request, 'sku' ) ?? '' );

		if ( null === $answer ) {
			return RestErrors::product_not_found();
		}

		// An empty list would be written as [] and not as {}.
		return self::respond( [ 'countries' => [] === $answer['countries'] ? new \stdClass() : $answer['countries'] ] + $answer );
	}

	protected function schema_title(): string {
		return 'cetech_de_product_fees';
	}

	protected function item_schema(): array {
		return RestSchemas::product_fees();
	}

	/** @return array<string, array<string, mixed>> */
	private static function write_args(): array {
		return [
			'currency' => [
				'description' => 'The currency of every amount in this request. The shop\'s own, or one it has a rate for.',
				'type'        => 'string',
				'pattern'     => '^[A-Z]{3}$',
				'required'    => true,
			],
			'products' => [
				'description' => 'Each product once. What is sent replaces all countries of that product; an empty object takes them all away.',
				'type'        => 'array',
				'minItems'    => 1,
				'maxItems'    => self::MAX_PRODUCTS,
				'required'    => true,
				'items'       => [
					'type'       => 'object',
					'required'   => [ 'sku', 'countries' ],
					'properties' => [
						'sku'       => [ 'type' => 'string', 'description' => 'The SKU of a product or a variation. A variation without a country takes that country from its product.' ],
						'countries' => [
							'type'        => 'object',
							'description' => 'Two-letter country code to amounts for one piece, as texts such as "120.50": `delivery`, `import_duty` and `customs_fee` are needed, zero included. `further_piece` is the delivery of each piece after the dearest one of the parcel, never above `delivery`; without it every piece pays `delivery`. A country that is left out is not sold to.',
						],
					],
				],
			],
			'dry_run'  => [
				'description' => 'Answer as if it were saved, and save nothing.',
				'type'        => 'boolean',
				'default'     => false,
			],
		];
	}
}
