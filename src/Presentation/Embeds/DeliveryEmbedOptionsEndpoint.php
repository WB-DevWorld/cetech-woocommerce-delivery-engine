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

	/**
	 * @param \Closure(): bool                                         $enabled
	 * @param callable(int, int, ?MatchingLocation, int): array<string, mixed> $build_payload
	 */
	public function __construct(
		private \Closure $enabled,
		callable $build_payload,
		private CustomerBrowsingLocationStore $browsing_store,
		private EmbedLocationPolicy $policy
	) {
		$this->build_payload = \Closure::fromCallable( $build_payload );
	}

	public function register(): void {
		add_action( 'wp_ajax_' . EmbedNames::OPTIONS_ACTION, [ $this, 'handle' ] );
		add_action( 'wp_ajax_nopriv_' . EmbedNames::OPTIONS_ACTION, [ $this, 'handle' ] );
	}

	public function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- respond() verifies the nonce.
		$result = $this->respond( wp_unslash( $_POST ) );
		if ( $result['ok'] ) {
			wp_send_json_success( $result['data'] );
		}

		wp_send_json_error( $result['data'], 400 );
	}

	/**
	 * @param array<string, mixed> $request Unslashed request fields.
	 *
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	public function respond( array $request ): array {
		$nonce = isset( $request['nonce'] ) && is_string( $request['nonce'] ) ? sanitize_text_field( $request['nonce'] ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, EmbedNames::OPTIONS_ACTION ) || ! ( $this->enabled )() ) {
			return [
				'ok'   => false,
				'data' => [ 'message' => __( 'Delivery options are temporarily unavailable. Please try again.', 'cetech-woocommerce-delivery-engine' ) ],
			];
		}

		$location = EmbedLocationPolicy::from_request( $request );
		if ( $location->isPresent() && $this->policy->may_persist_browsing( $location ) ) {
			$this->browsing_store->save( $location );
		}

		$items = [];
		foreach ( self::parse_items( $request['items'] ?? '' ) as $key => [ $product_id, $variation_id, $quantity ] ) {
			$items[ $key ] = ( $this->build_payload )( $product_id, $variation_id, $location->isPresent() ? $location : null, $quantity );
		}

		return [
			'ok'   => true,
			'data' => [ 'items' => $items ],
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
