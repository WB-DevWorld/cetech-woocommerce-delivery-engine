<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

/**
 * `rest_post_dispatch` for the `cetech-de/v1` namespace only: echoes the request id, and gives
 * every error the shape `{ code, message, data: { status, request_id } }`, including errors that
 * WordPress raises itself (unknown route, invalid parameter). A rate-limit error also gets its
 * `Retry-After` header here, because WP_Error cannot carry headers.
 */
final class RestResponseDecorator {

	public const RETRY_AFTER = 'Retry-After';

	public function __construct( private readonly RequestIds $ids ) {
	}

	public function decorate( mixed $response, mixed $server = null, mixed $request = null ): mixed {
		unset( $server );
		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request || ! RestApi::owns_route( (string) $request->get_route() ) ) {
			return $response;
		}

		$id = $this->ids->for_request( $request );
		$response->header( RequestIds::HEADER, $id );

		$data = $response->get_data();
		if ( $response->get_status() >= 400 && is_array( $data ) && isset( $data['code'] ) ) {
			$inner               = is_array( $data['data'] ?? null ) ? $data['data'] : [];
			$inner['status']     = (int) ( $inner['status'] ?? $response->get_status() );
			$inner['request_id'] = $id;
			if ( isset( $inner['retry_after'] ) ) {
				$response->header( self::RETRY_AFTER, (string) max( 1, (int) $inner['retry_after'] ) );
			}
			$data['data'] = $inner;
			$response->set_data( $data );
		}

		return $response;
	}
}
