<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;

/**
 * AJAX: delivery options for several product contexts and one destination in one request
 * (DE-EMBED-002). The page store in assets/embeds/delivery-embeds.js gathers every component's
 * request made in the same moment and sends them together.
 *
 * Each item's payload is exactly what the product page's own endpoint returns
 * (MatchingLocationOptionsEndpoint::build_payload): the server decides, the browser only shows it.
 */
final class DeliveryEmbedOptionsEndpoint {

	private \Closure $build_payload;

	private EmbedProductGate $products;

	/**
	 * @param \Closure(): bool                                         $enabled
	 * @param callable(int, int, ?MatchingLocation, int): array<string, mixed> $build_payload
	 */
	public function __construct(
		private \Closure $enabled,
		callable $build_payload,
		private CustomerBrowsingLocationStore $browsing_store,
		private EmbedLocationPolicy $policy,
		?EmbedProductGate $products = null
	) {
		$this->build_payload = \Closure::fromCallable( $build_payload );
		$this->products      = $products ?? new EmbedProductGate();
	}

	public function register(): void {
		add_action( 'wp_ajax_' . EmbedNames::OPTIONS_ACTION, [ $this, 'handle' ] );
		add_action( 'wp_ajax_nopriv_' . EmbedNames::OPTIONS_ACTION, [ $this, 'handle' ] );
	}

	public function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- respond() verifies the nonce.
		$result = $this->respond( wp_unslash( $_POST ), (string) ( $_SERVER['REMOTE_ADDR'] ?? '0' ) );
		if ( $result['ok'] ) {
			wp_send_json_success( $result['data'] );
		}

		wp_send_json_error( $result['data'], $result['status'] );
	}

	/**
	 * @param array<string, mixed> $request Unslashed request fields.
	 * @param string               $client  The caller's IP address, for the per-IP throttle.
	 *
	 * @return array{ok: bool, status: int, data: array<string, mixed>}
	 */
	public function respond( array $request, string $client = '0' ): array {
		$nonce = isset( $request['nonce'] ) && is_string( $request['nonce'] ) ? sanitize_text_field( $request['nonce'] ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, EmbedNames::OPTIONS_ACTION ) || ! ( $this->enabled )() ) {
			return [
				'ok'     => false,
				'status' => 400,
				'data'   => [ 'message' => __( 'Delivery options are temporarily unavailable. Please try again.', 'cetech-woocommerce-delivery-engine' ) ],
			];
		}

		$requested = self::parse_items( $request['items'] ?? '' );
		if ( ! $this->allow_request( $client, max( 1, count( $requested ) ) ) ) {
			return [
				'ok'     => false,
				'status' => 429,
				'data'   => [ 'message' => __( 'Please wait and try again.', 'cetech-woocommerce-delivery-engine' ) ],
			];
		}

		$location = EmbedLocationPolicy::from_request( $request );
		if ( $location->isPresent() && $this->policy->may_persist_browsing( $location ) ) {
			$this->browsing_store->save( $location );
		}

		$items = [];
		foreach ( $requested as $key => [ $product_id, $variation_id, $quantity ] ) {
			$items[ $key ] = $this->products->allows( $product_id, $variation_id )
				? ( $this->build_payload )( $product_id, $variation_id, $location->isPresent() ? $location : null, $quantity )
				: self::unavailable();
		}

		return [
			'ok'     => true,
			'status' => 200,
			'data'   => [ 'items' => $items ],
		];
	}

	/**
	 * Per-IP throttle like the storefront geography endpoint's, with its own transient prefix.
	 * Each product context in a batch counts once.
	 */
	private function allow_request( string $client, int $cost ): bool {
		$key  = EmbedNames::OPTIONS_RATE_PREFIX . md5( $client );
		$hits = (int) get_transient( $key );
		if ( $hits + $cost > EmbedNames::OPTIONS_RATE_LIMIT ) {
			return false;
		}
		set_transient( $key, $hits + $cost, MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * A product that is not published, password protected or not purchasable gets no options.
	 *
	 * @return array<string, mixed>
	 */
	private static function unavailable(): array {
		return [
			'status'            => 'unavailable',
			'message'           => __( 'Delivery options are not available for this product.', 'cetech-woocommerce-delivery-engine' ),
			'options'           => [],
			'requires_location' => false,
		];
	}

	/**
	 * Distinct product contexts, at most EmbedNames::MAX_BATCH_ITEMS, keyed `product:variation:quantity`.
	 *
	 * @return array<string, array{0: int, 1: int, 2: int}>
	 */
	public static function parse_items( mixed $raw ): array {
		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $decoded ) ) {
			return [];
		}

		$items = [];
		foreach ( $decoded as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$product_id   = self::positive_int( $item['product_id'] ?? 0 );
			$variation_id = self::positive_int( $item['variation_id'] ?? 0 );
			$quantity     = max( 1, min( 9999, self::positive_int( $item['quantity'] ?? 1 ) ) );
			if ( $product_id <= 0 ) {
				continue;
			}
			$items[ $product_id . ':' . $variation_id . ':' . $quantity ] = [ $product_id, $variation_id, $quantity ];
			if ( count( $items ) >= EmbedNames::MAX_BATCH_ITEMS ) {
				break;
			}
		}

		return $items;
	}

	private static function positive_int( mixed $value ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}

		return is_string( $value ) && 1 === preg_match( '/\A[0-9]{1,18}\z/', $value ) ? (int) $value : 0;
	}
}
