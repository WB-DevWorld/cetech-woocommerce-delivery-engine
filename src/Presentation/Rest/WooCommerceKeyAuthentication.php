<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

/**
 * Lets a WooCommerce REST key authenticate on `cetech-de/` routes (Commerce Bridge note §4, check 3).
 *
 * WooCommerce's key authentication (`WC_REST_Authentication`, on `determine_current_user`) runs
 * only when `is_request_to_rest_api()` is true, which by default matches `wp-json/wc/` and
 * `wp-json/wc-` request URIs. This filter adds `cetech-de/` and nothing else: the namespace root
 * with its slash, in the pretty-permalink path or in a `rest_route` query. WooCommerce then also
 * applies its own key permission check (a read key may only GET).
 *
 * Timing: WordPress resolves the current user once. The filter is added when the module registers
 * (plugins_loaded, priority 20), before core sets up the user; a plugin that resolves the user even
 * earlier would make a key fail here, and the order block on `/wc/v3/orders` stays the supported
 * path. Proven on a site only when L9 runs it on staging.
 */
final class WooCommerceKeyAuthentication {

	public const FILTER = 'woocommerce_rest_is_request_to_rest_api';

	/** @var \Closure(): string */
	private \Closure $request_uri;

	/** @var \Closure(): string */
	private \Closure $rest_prefix;

	/**
	 * @param (callable(): string)|null $request_uri Production reads REQUEST_URI.
	 * @param (callable(): string)|null $rest_prefix Production uses rest_get_url_prefix().
	 */
	public function __construct( ?callable $request_uri = null, ?callable $rest_prefix = null ) {
		$this->request_uri = null === $request_uri
			? ( static fn (): string => isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '' )
			: \Closure::fromCallable( $request_uri );
		$this->rest_prefix = null === $rest_prefix
			? ( static fn (): string => function_exists( 'rest_get_url_prefix' ) ? (string) rest_get_url_prefix() : 'wp-json' )
			: \Closure::fromCallable( $rest_prefix );
	}

	public function filter( mixed $is_request_to_rest_api ): bool {
		return true === (bool) $is_request_to_rest_api || $this->is_request_to_own_namespace();
	}

	public function is_request_to_own_namespace(): bool {
		$uri = ( $this->request_uri )();
		if ( '' === $uri ) {
			return false;
		}
		$root   = RestApi::VENDOR . '/';
		$prefix = trim( ( $this->rest_prefix )(), '/' );
		$path   = rawurldecode( (string) parse_url( $uri, PHP_URL_PATH ) );
		if ( '' !== $prefix && str_contains( '/' . ltrim( $path, '/' ), '/' . $prefix . '/' . $root ) ) {
			return true;
		}
		$query = (string) parse_url( $uri, PHP_URL_QUERY );
		if ( '' === $query ) {
			return false;
		}
		parse_str( $query, $params );
		$route = $params['rest_route'] ?? null;

		return is_string( $route ) && str_starts_with( '/' . ltrim( $route, '/' ), '/' . $root );
	}
}
