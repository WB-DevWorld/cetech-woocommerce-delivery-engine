<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Application\Api\ApiCollectionPage;
use CetechDeliveryEngine\Application\Api\PublicPayloadGuard;
use CetechDeliveryEngine\Presentation\Rest\RestApi;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * Base of the `cetech-de/v1` controllers. A controller only translates HTTP to and from
 * an application read model (DE-API-002): it parses parameters, calls the read model, and shapes
 * the response. Every route has a permission callback and a schema.
 */
abstract class RestReadController {

	/** @var array<string, mixed>|null */
	private ?array $schema = null;

	public function __construct( protected readonly RestAuthorization $authorization ) {
	}

	abstract public function register_routes(): void;

	/**
	 * The JSON Schema of this controller's resource (DE-API-004).
	 *
	 * @return array<string, mixed>
	 */
	abstract protected function item_schema(): array;

	abstract protected function schema_title(): string;

	/**
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		if ( null === $this->schema ) {
			$this->schema = array_merge(
				[
					'$schema' => RestSchemas::DRAFT,
					'title'   => $this->schema_title(),
				],
				$this->item_schema()
			);
		}

		return $this->schema;
	}

	/**
	 * The `schema` callback of every route (served on OPTIONS).
	 *
	 * @return array<string, mixed>
	 */
	public function get_public_item_schema(): array {
		return $this->get_item_schema();
	}

	/**
	 * @param array<string, mixed> $args
	 */
	protected function register_get( string $route, callable $callback, callable $permission, array $args = [] ): void {
		$this->register( RestApi::READABLE, $route, $callback, $permission, [ $this, 'get_public_item_schema' ], $args );
	}

	/**
	 * The only place in the plugin that registers a REST route.
	 *
	 * @param array<string, mixed> $args
	 */
	protected function register( string $method, string $route, callable $callback, callable $permission, callable $schema, array $args ): void {
		register_rest_route(
			RestApi::NAMESPACE,
			$route,
			[
				[
					'methods'             => $method,
					'callback'            => $callback,
					'permission_callback' => $permission,
					'args'                => $args,
				],
				'schema' => $schema,
			]
		);
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	protected static function paging_args( int $default_per_page, int $max_per_page ): array {
		return [
			'page'     => [
				'description' => 'Page of the collection, from 1.',
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			],
			'per_page' => [
				'description' => 'Items per page.',
				'type'        => 'integer',
				'default'     => $default_per_page,
				'minimum'     => 1,
				'maximum'     => $max_per_page,
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	protected static function id_arg(): array {
		return [
			'id' => [
				'description' => 'Numeric id.',
				'type'        => 'integer',
				'minimum'     => 1,
				'required'    => true,
			],
		];
	}

	protected static function int_param( mixed $request, string $name, int $default ): int {
		$value = $request instanceof \WP_REST_Request ? $request->get_param( $name ) : null;
		if ( is_int( $value ) ) {
			return $value;
		}

		return is_string( $value ) && 1 === preg_match( '/\A-?[0-9]{1,9}\z/', $value ) ? (int) $value : $default;
	}

	protected static function string_param( mixed $request, string $name ): ?string {
		$value = $request instanceof \WP_REST_Request ? $request->get_param( $name ) : null;

		return is_string( $value ) ? $value : null;
	}

	/**
	 * A public payload, after the fail-closed privacy check.
	 *
	 * @param array<string, mixed> $payload
	 */
	protected static function respond( array $payload, int $status = 200 ): \WP_REST_Response|\WP_Error {
		if ( [] !== PublicPayloadGuard::violations( $payload ) ) {
			return RestErrors::unavailable();
		}

		return new \WP_REST_Response( $payload, $status );
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	protected static function respond_page( array $payload, ApiCollectionPage $page ): \WP_REST_Response|\WP_Error {
		$response = self::respond( $payload );
		if ( $response instanceof \WP_REST_Response ) {
			$response->header( 'X-WP-Total', (string) $page->total );
			$response->header( 'X-WP-TotalPages', (string) $page->total_pages() );
		}

		return $response;
	}
}
