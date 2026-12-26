<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

/**
 * Lets a WooCommerce REST key authenticate on `cetech-de/` routes (Commerce Bridge note §4, check 3).
 *
 * WooCommerce's key authentication (`WC_REST_Authentication`, on `determine_current_user`) runs
 * only when `is_request_to_rest_api()` is true, which by default matches `wp-json/wc/` and
 * `wp-json/wc-` request URIs. This filter adds requests whose REST route **starts with**
 * `/cetech-de/` (case-insensitive, as WordPress matches routes), and nothing else:
 * - the pretty-permalink path `{home path}/{rest prefix}/cetech-de/…`, or the PATHINFO form
 *   `{home path}/index.php/{rest prefix}/cetech-de/…`;
 * - the plain-permalink query `?rest_route=/cetech-de/…`.
 * A `cetech-de/` segment later in some other route's path does not count. WooCommerce then also
 * applies its own key permission check (a read key may only GET).
 *
 * Timing: WordPress resolves the current user once. The filter is added when the module registers
 * (plugins_loaded, priority 20), before core sets up the user; a plugin that resolves the user even
 * earlier would make a key fail here, and the order block on `/wc/v3/orders` stays the supported
 * path. CI signs in with a key on a clean site (`scripts/qualification/rest-woocommerce-key.php`);
 * it also worked on staging with its other plugins on 26 December 2026. The live shop is untried.
 */
final class WooCommerceKeyAuthentication {

	public const FILTER = 'woocommerce_rest_is_request_to_rest_api';

	/** @var \Closure(): string */
	private \Closure $request_uri;

	/** @var \Closure(): string */
	private \Closure $rest_prefix;

	/** @var \Closure(): string */
	private \Closure $home_path;

	/**
	 * @param (callable(): string)|null $request_uri Production reads REQUEST_URI.
	 * @param (callable(): string)|null $rest_prefix Production uses rest_get_url_prefix().
	 * @param (callable(): string)|null $home_path   Production uses the path of home_url().
	 */
	public function __construct( ?callable $request_uri = null, ?callable $rest_prefix = null, ?callable $home_path = null ) {
		$this->request_uri = null === $request_uri
			? ( static fn (): string => isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '' )
			: \Closure::fromCallable( $request_uri );
		$this->rest_prefix = null === $rest_prefix
			? ( static fn (): string => function_exists( 'rest_get_url_prefix' ) ? (string) rest_get_url_prefix() : 'wp-json' )
			: \Closure::fromCallable( $rest_prefix );
		$this->home_path = null === $home_path
			? ( static fn (): string => function_exists( 'home_url' ) ? (string) parse_url( (string) home_url( '/' ), PHP_URL_PATH ) : '' )
			: \Closure::fromCallable( $home_path );
	}

	public function filter( mixed $is_request_to_rest_api ): bool {
		return true === (bool) $is_request_to_rest_api || $this->is_request_to_own_namespace();
	}

	public function is_request_to_own_namespace(): bool {
		$uri = ( $this->request_uri )();
		if ( '' === $uri ) {
			return false;
		}
		$own = '/' . RestApi::VENDOR . '/';

		// Plain permalinks: the route is the rest_route query value.
		$query = (string) parse_url( $uri, PHP_URL_QUERY );
		if ( '' !== $query ) {
			parse_str( $query, $params );
			$route = $params['rest_route'] ?? null;
			if ( is_string( $route ) ) {
				return self::starts_with( $route, $own );
			}
		}

		// Pretty permalinks: the path is the home path, the REST prefix, then the route.
		$prefix = trim( ( $this->rest_prefix )(), '/' );
		if ( '' === $prefix ) {
			return false;
		}
		$path = rawurldecode( (string) parse_url( $uri, PHP_URL_PATH ) );
		$home = rtrim( ( $this->home_path )(), '/' );
		foreach ( [ $home . '/' . $prefix, $home . '/index.php/' . $prefix ] as $base ) {
			if ( self::starts_with( $path, $base . $own ) ) {
				return true;
			}
		}

		return false;
	}

	private static function starts_with( string $value, string $start ): bool {
		return 0 === strncasecmp( $value, $start, strlen( $start ) );
	}
}
