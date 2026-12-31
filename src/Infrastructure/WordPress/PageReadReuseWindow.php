<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\WordPress;

use CetechDeliveryEngine\Application\CustomerContext\MatchingLocationOptionsEndpoint;
use CetechDeliveryEngine\Infrastructure\Persistence\PageReadReuse;

/**
 * Decides which requests may reuse a delivery-setting read.
 *
 * Only a shopper looking at a page (GET), the cart block asking for the cart, or one of the LOOKUPS: requests that
 * only show delivery options or totals and decide nothing. Adding to the cart reads everything again at the moment
 * WooCommerce asks whether the goods may be added, and uses those answers until the end of that one request; the
 * checkout checks price, stock and pause once more. Checking out, paying, admin, background work and the command
 * line always read the database again for every check, because a pause or a changed price has to be noticed there
 * at once. Nothing is ever kept for the next request.
 */
final class PageReadReuseWindow {
	/** Links that change the cart or an order although they are ordinary page addresses. */
	private const ACTION_ARGUMENTS = [ 'add-to-cart', 'remove_item', 'undo_item', 'order_again', 'cancel_order', 'pay_for_order', 'wc-ajax', 'wc-api', 'rest_route' ];

	/** Requests in the background of a page that only show something: by WooCommerce's `wc-ajax`, or by `action` at admin-ajax.php. */
	private const LOOKUPS = [
		'wc-ajax' => [ 'get_refreshed_fragments', 'update_order_review' ],
		'action'  => [ MatchingLocationOptionsEndpoint::ACTION ],
	];

	/** The first moment of each way to add to the cart, place an order or pay for one. */
	private const DECISION_HOOKS = [
		'woocommerce_store_api_validate_add_to_cart',
		'woocommerce_before_checkout_process',
		'woocommerce_checkout_process',
		'woocommerce_checkout_create_order',
		'woocommerce_checkout_order_processed',
		'woocommerce_store_api_checkout_update_order_from_request',
		'woocommerce_store_api_checkout_order_processed',
		'woocommerce_before_pay_action',
	];

	private bool $closed = false;

	/**
	 * @param array<string, mixed> $server
	 * @param array<string, mixed> $query
	 */
	public static function allows_page( array $server, array $query, bool $background, string $rest_prefix = 'wp-json' ): bool {
		if ( $background || 'GET' !== ( $server['REQUEST_METHOD'] ?? '' ) ) {
			return false;
		}

		foreach ( self::ACTION_ARGUMENTS as $argument ) {
			if ( array_key_exists( $argument, $query ) ) {
				return false;
			}
		}

		return ! str_contains( (string) ( $server['REQUEST_URI'] ?? '' ), '/' . trim( $rest_prefix, '/' ) . '/' );
	}

	/**
	 * @param array<string, mixed> $query   The address's own arguments.
	 * @param array<string, mixed> $request Arguments of the address and the form together.
	 */
	public static function allows_lookup( array $query, array $request, bool $admin_ajax ): bool {
		foreach ( [ 'add-to-cart', 'remove_item', 'undo_item', 'order_again', 'cancel_order', 'pay_for_order' ] as $argument ) {
			if ( array_key_exists( $argument, $request ) ) {
				return false;
			}
		}

		return $admin_ajax
			? in_array( $request['action'] ?? null, self::LOOKUPS['action'], true )
			: in_array( $query['wc-ajax'] ?? null, self::LOOKUPS['wc-ajax'], true );
	}

	/** @param array<string, mixed> $request Arguments of the address and the form together. */
	public static function is_add_to_cart( array $query, array $request ): bool {
		foreach ( [ 'remove_item', 'undo_item', 'order_again', 'cancel_order', 'pay_for_order', 'woocommerce-process-checkout-nonce' ] as $argument ) {
			if ( array_key_exists( $argument, $request ) ) {
				return false;
			}
		}

		return ( array_key_exists( 'add-to-cart', $request ) && ! array_key_exists( 'wc-ajax', $query ) ) || 'add_to_cart' === ( $query['wc-ajax'] ?? null );
	}

	public function register(): void {
		$background = is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
		$idle       = wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$lookup = ! $idle && self::allows_lookup( $_GET, $_REQUEST, isset( $_REQUEST['action'] ) && is_admin() && wp_doing_ajax() );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$adds = ! $idle && self::is_add_to_cart( $_GET, $_REQUEST );

		if ( ! $lookup && ! $adds && ( $background || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			return;
		}

		foreach ( self::DECISION_HOOKS as $hook ) {
			add_filter( $hook, [ $this, 'close' ], PHP_INT_MIN );
		}

		add_filter( 'woocommerce_add_to_cart_validation', [ $this, $adds ? 'read_again' : 'close' ], PHP_INT_MIN );
		add_filter( 'query', [ $this, 'forget_on_write' ] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $lookup || $adds || self::allows_page( $_SERVER, $_GET, false, rest_get_url_prefix() ) ) {
			PageReadReuse::open();
			return;
		}

		add_filter( 'rest_request_before_callbacks', [ $this, 'open_for_cart_request' ], PHP_INT_MIN, 3 );
	}

	public function open_for_cart_request( mixed $response, mixed $handler = null, mixed $request = null ): mixed {
		if ( ! $this->closed && $request instanceof \WP_REST_Request && 'GET' === $request->get_method() && 1 === preg_match( '#^/wc/store(/v1)?/cart$#', $request->get_route() ) ) {
			PageReadReuse::open();
		}

		return $response;
	}

	/** Closes for the rest of the request and hands the filtered value on unchanged. */
	public function close( mixed $value = null ): mixed {
		PageReadReuse::close();
		$this->closed = true;

		return $value;
	}

	/** The goods are being added now: nothing read before this moment counts any more. */
	public function read_again( mixed $value = null ): mixed {
		PageReadReuse::forget();

		return $value;
	}

	public function forget_on_write( mixed $sql ): mixed {
		if ( is_string( $sql ) && str_contains( $sql, 'delivery_engine_' ) && 1 !== preg_match( '/^\s*\(?\s*(SELECT|SHOW|DESCRIBE|EXPLAIN)\b/i', $sql ) ) {
			PageReadReuse::forget();
		}

		return $sql;
	}
}
