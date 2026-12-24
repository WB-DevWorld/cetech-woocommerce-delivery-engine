<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

use CetechDeliveryEngine\Presentation\Rest\Controllers\RestReadController;

/**
 * The `cetech-de/v1` namespace (M8 item 1, DE-API-001): reads, and two shipment writes that need an
 * idempotency key.
 *
 * Registered only while the `enable_rest_api` switch is on (RestApiModule). Every route has a
 * permission callback and a JSON Schema, and is described in docs/api/cetech-de-v1.openapi.json.
 * Stability: experimental until Frank classifies it (DE-API-011).
 */
final class RestApi {

	public const VENDOR = 'cetech-de';

	public const VERSION = 'v1';

	public const NAMESPACE = self::VENDOR . '/' . self::VERSION;

	/** WP_REST_Server::READABLE, kept literal so registration does not need the server class. */
	public const READABLE = 'GET';

	/** WP_REST_Server::CREATABLE. */
	public const CREATABLE = 'POST';

	/**
	 * @param list<RestReadController> $controllers
	 */
	public function __construct( private readonly array $controllers ) {
	}

	/** Hooked to `rest_api_init`. */
	public function register_routes(): void {
		foreach ( $this->controllers as $controller ) {
			$controller->register_routes();
		}
	}

	/**
	 * @return list<RestReadController>
	 */
	public function controllers(): array {
		return $this->controllers;
	}

	/**
	 * Whether a requested REST route belongs to this plugin's namespace. Case-insensitive, as
	 * WordPress's own route matching is (`WP_REST_Server` matches with the `i` modifier).
	 */
	public static function owns_route( string $route ): bool {
		$own   = '/' . self::NAMESPACE;
		$route = strtolower( $route );

		return $own === $route || str_starts_with( $route, $own . '/' );
	}
}
