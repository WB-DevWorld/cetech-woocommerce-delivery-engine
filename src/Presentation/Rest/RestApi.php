<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

use CetechDeliveryEngine\Presentation\Rest\Controllers\RestReadController;

/**
 * The read-only `cetech-de/v1` namespace (M8 item 1, DE-API-001).
 *
 * Registered only while the `enable_rest_api` switch is on (RestApiModule). Every route is GET, has
 * a permission callback and a JSON Schema, and is described in docs/api/cetech-de-v1.openapi.json.
 * Stability: experimental until Frank classifies it (DE-API-011).
 */
final class RestApi {

	public const VENDOR = 'cetech-de';

	public const VERSION = 'v1';

	public const NAMESPACE = self::VENDOR . '/' . self::VERSION;

	/** WP_REST_Server::READABLE, kept literal so registration does not need the server class. */
	public const READABLE = 'GET';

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

	/** Whether a matched REST route belongs to this plugin's namespace. */
	public static function owns_route( string $route ): bool {
		$own = '/' . self::NAMESPACE;

		return $own === $route || str_starts_with( $route, $own . '/' );
	}
}
