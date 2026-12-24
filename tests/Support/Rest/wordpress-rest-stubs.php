<?php

declare(strict_types=1);

/**
 * Minimal WordPress REST stand-ins for the `cetech-de/v1` unit tests (no WordPress boot).
 *
 * Every symbol is guarded, so a test that already declared one keeps its own. WP_Error follows the
 * same insertion-order behaviour as EmergencyCheckoutHooksTest's stand-in, so whichever loads first
 * serves both. These prove the plugin's own code paths only, not WordPress's REST server.
 */

if ( ! class_exists( 'WP_Error', false ) ) {
	class WP_Error {
		/** @var array<string, list<string>> */
		private array $errors = [];
		/** @var array<string, mixed> */
		private array $data = [];

		public function __construct( string $code = '', string $message = '', mixed $data = null ) {
			if ( '' !== $code ) {
				$this->add( $code, $message, $data );
			}
		}

		public function add( string $code, string $message, mixed $data = null ): void {
			$this->errors[ $code ][] = $message;
			if ( null !== $data ) {
				$this->data[ $code ] = $data;
			}
		}

		/** @return list<string> */
		public function get_error_codes(): array {
			return array_keys( $this->errors );
		}

		public function get_error_code(): string {
			return $this->get_error_codes()[0] ?? '';
		}

		public function get_error_message( string $code = '' ): string {
			return $this->errors[ '' === $code ? $this->get_error_code() : $code ][0] ?? '';
		}

		public function get_error_data( string $code = '' ): mixed {
			return $this->data[ '' === $code ? $this->get_error_code() : $code ] ?? null;
		}

		public function has_errors(): bool {
			return [] !== $this->errors;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request', false ) ) {
	class WP_REST_Request implements ArrayAccess {
		/** @var array<string, mixed> */
		private array $params = [];
		/** @var array<string, list<string>> */
		private array $headers = [];

		public function __construct( private string $method = 'GET', private string $route = '' ) {
		}

		public function get_method(): string {
			return $this->method;
		}

		public function get_route(): string {
			return $this->route;
		}

		public function set_route( string $route ): void {
			$this->route = $route;
		}

		public function get_param( string $key ): mixed {
			return $this->params[ $key ] ?? null;
		}

		public function has_param( string $key ): bool {
			return array_key_exists( $key, $this->params );
		}

		public function set_param( string $key, mixed $value ): void {
			$this->params[ $key ] = $value;
		}

		/** @var array<string, mixed> */
		private array $url_params = [];

		/** @return array<string, mixed> */
		public function get_url_params(): array {
			return $this->url_params;
		}

		/** @param array<string, mixed> $params */
		public function set_url_params( array $params ): void {
			$this->url_params = $params;
		}

		/** @return array<string, mixed> */
		public function get_params(): array {
			return $this->params;
		}

		public function get_header( string $key ): ?string {
			$values = $this->headers[ self::canonical( $key ) ] ?? null;

			return null === $values ? null : implode( ',', $values );
		}

		public function set_header( string $key, string $value ): void {
			$this->headers[ self::canonical( $key ) ] = [ $value ];
		}

		public function offsetExists( mixed $offset ): bool {
			return isset( $this->params[ $offset ] );
		}

		public function offsetGet( mixed $offset ): mixed {
			return $this->get_param( (string) $offset );
		}

		public function offsetSet( mixed $offset, mixed $value ): void {
			$this->set_param( (string) $offset, $value );
		}

		public function offsetUnset( mixed $offset ): void {
			unset( $this->params[ $offset ] );
		}

		/** WordPress canonicalises header names: lower case, dashes to underscores. */
		private static function canonical( string $key ): string {
			return str_replace( '-', '_', strtolower( $key ) );
		}
	}
}

if ( ! class_exists( 'WP_REST_Response', false ) ) {
	class WP_REST_Response {
		/** @var array<string, string> */
		private array $headers = [];

		public function __construct( private mixed $data = null, private int $status = 200, array $headers = [] ) {
			foreach ( $headers as $key => $value ) {
				$this->header( (string) $key, (string) $value );
			}
		}

		public function get_data(): mixed {
			return $this->data;
		}

		public function set_data( mixed $data ): void {
			$this->data = $data;
		}

		public function get_status(): int {
			return $this->status;
		}

		public function set_status( int $status ): void {
			$this->status = $status;
		}

		public function header( string $key, string $value, bool $replace = true ): void {
			if ( $replace || ! isset( $this->headers[ $key ] ) ) {
				$this->headers[ $key ] = $value;
			} else {
				$this->headers[ $key ] .= ', ' . $value;
			}
		}

		/** @return array<string, string> */
		public function get_headers(): array {
			return $this->headers;
		}

		public function is_error(): bool {
			return $this->status >= 400;
		}
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	/**
	 * @param array<int|string, mixed> $args
	 */
	function register_rest_route( string $route_namespace, string $route, array $args = [], bool $override = false ): bool {
		unset( $override );
		$GLOBALS['cetech_de_test_rest_routes'][] = [
			'namespace' => $route_namespace,
			'route'     => $route,
			'args'      => $args,
		];

		return true;
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof WP_Error;
	}
}
