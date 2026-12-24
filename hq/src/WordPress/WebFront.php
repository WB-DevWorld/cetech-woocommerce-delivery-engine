<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

use CetechDeliveryHq\Api\HqApi;
use CetechDeliveryHq\Api\Request;

/**
 * Serves HqApi under `/wp-json/cetech-de/v1/hq`. It answers before WordPress looks for a route, so
 * that HQ's own key check, body rules and error form apply to every call and nothing goes round
 * them. WordPress accounts play no part.
 */
final class WebFront {

	public const BASE = '/cetech-de/v1/hq';

	/**
	 * @param \Closure(): HqApi $api
	 * @param \Closure(): bool  $is_private Whether nobody on the way can read this request.
	 */
	public function __construct( private readonly \Closure $api, private readonly \Closure $is_private ) {
	}

	/** Hooked to `rest_pre_dispatch`. */
	public function answer( mixed $result, mixed $server, mixed $request ): mixed {
		if ( ! $request instanceof \WP_REST_Request ) {
			return $result;
		}
		$route = (string) $request->get_route();
		if ( self::BASE !== $route && ! str_starts_with( $route, self::BASE . '/' ) ) {
			return $result;
		}
		if ( ! ( $this->is_private )() ) {
			return self::reply( 403, [ 'type' => 'about:blank', 'title' => 'Forbidden call', 'status' => 403, 'detail' => 'Call HQ over HTTPS.', 'code' => 'forbidden_call' ], [ 'Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store' ] );
		}
		$headers = [];
		foreach ( $request->get_headers() as $name => $values ) {
			$headers[ str_replace( '_', '-', (string) $name ) ] = implode( ', ', (array) $values );
		}
		$query = $request->get_query_params();
		unset( $query['rest_route'] );
		foreach ( $query as $name => $value ) {
			// A list in the address is not something the contract has; HQ refuses the unknown name.
			$query[ $name ] = is_string( $value ) ? $value : '';
		}
		$answer = ( $this->api )()->handle( new Request( $request->get_method(), self::path_as_sent( $route ), $query, $headers, (string) $request->get_body() ) );

		return self::reply( $answer->status, $answer->body, $answer->headers );
	}

	/** The path the client signed: still percent-encoded, which WordPress's own route no longer is. */
	private static function path_as_sent( string $route ): string {
		$path  = (string) parse_url( isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH );
		$start = strpos( $path, self::BASE . '/' );

		return false === $start ? substr( $route, strlen( self::BASE ) ) : substr( $path, $start + strlen( self::BASE ) );
	}

	/**
	 * @param array<string, mixed>|null $body
	 * @param array<string, string>     $headers
	 */
	private static function reply( int $status, ?array $body, array $headers ): \WP_REST_Response {
		return new \WP_REST_Response( $body, $status, $headers );
	}
}
