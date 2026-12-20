<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

use CetechDeliveryEngine\Application\Api\OrderDelivery\OrderDeliveryBlockReader;
use CetechDeliveryEngine\Application\Api\PublicPayloadGuard;

/**
 * Adds the order delivery block to WooCommerce's own order REST response under `cetech_delivery`
 * (`/wc/v3/orders` and `/wc/v3/orders/{id}`), so a reader with an existing WooCommerce key gets it
 * without a client change. Added only while the REST API switch is on (RestApiModule).
 *
 * WooCommerce has already checked that the caller may read the order. `_fields` is honoured: the
 * block is not built when the caller did not ask for it. A failure never breaks the WooCommerce
 * response; the field is then null.
 */
final class WooCommerceOrderResponse {

	public const FILTER = 'woocommerce_rest_prepare_shop_order_object';

	public const FIELD = 'cetech_delivery';

	public function __construct( private readonly OrderDeliveryBlockReader $reader ) {
	}

	public function filter( mixed $response, mixed $order = null, mixed $request = null ): mixed {
		if ( ! $response instanceof \WP_REST_Response || ! $order instanceof \WC_Order ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || ! $this->field_requested( $request ) ) {
			return $response;
		}
		try {
			$block = $this->reader->for_order( $order );
			PublicPayloadGuard::assert_public( $block );
		} catch ( \Throwable ) {
			$block = null;
		}
		$data[ self::FIELD ] = $block;
		$response->set_data( $data );

		return $response;
	}

	private function field_requested( mixed $request ): bool {
		if ( ! $request instanceof \WP_REST_Request ) {
			return true;
		}
		$fields = $request->get_param( '_fields' );
		if ( null === $fields || '' === $fields || [] === $fields ) {
			return true;
		}
		$fields = is_array( $fields ) ? $fields : explode( ',', (string) $fields );
		foreach ( $fields as $field ) {
			$field = trim( (string) $field );
			if ( self::FIELD === $field || str_starts_with( $field, self::FIELD . '.' ) ) {
				return true;
			}
		}

		return false;
	}
}
