<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliverySetupReadModel;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * `GET /cetech-de/v1/products/{id}/delivery`: whether a product can be sold with delivery or
 * pickup, and which choices a shopper gets (staff read). Drafts are answered too, because the
 * question comes before a product is published.
 */
final class ProductDeliveryController extends RestReadController {

	public const ROUTE = '/products/(?P<id>[\d]+)/delivery';

	public const MAX_QUANTITY = 100000;

	private const PLACE = [
		'country'  => 'Two-letter country code. Give a place to get prices.',
		'state'    => 'Region or state code, as WooCommerce has it.',
		'city'     => 'Town or city.',
		'postcode' => 'Postcode.',
	];

	public function __construct( RestAuthorization $authorization, private readonly DeliverySetupReadModel $setup ) {
		parent::__construct( $authorization );
	}

	public function register_routes(): void {
		$this->register_get( self::ROUTE, [ $this, 'get_item' ], [ $this->authorization, 'staff_read' ], self::id_arg() + self::args() );
	}

	public function get_item( mixed $request ): \WP_REST_Response|\WP_Error {
		$place = [];
		foreach ( array_keys( self::PLACE ) as $name ) {
			$place[ $name ] = self::string_param( $request, $name ) ?? '';
		}
		try {
			$location = MatchingLocation::fromInput( $place );
			$answer   = $this->setup->product(
				self::int_param( $request, 'id', 0 ),
				self::int_param( $request, 'variation_id', 0 ),
				$location->isPresent() ? $location : null,
				self::int_param( $request, 'quantity', 1 )
			);
		} catch ( \Throwable ) {
			return RestErrors::unavailable();
		}

		return null === $answer ? RestErrors::product_not_found() : self::respond( $answer );
	}

	/** @return array<string, array<string, mixed>> */
	private static function args(): array {
		$args = [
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
		];
		foreach ( self::PLACE as $name => $description ) {
			$args[ $name ] = [ 'description' => $description, 'type' => 'string', 'maxLength' => 100 ];
		}

		return $args;
	}

	protected function schema_title(): string {
		return 'cetech_de_product_delivery';
	}

	protected function item_schema(): array {
		return RestSchemas::product_delivery();
	}
}
