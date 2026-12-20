<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;

/**
 * AJAX: save the site-wide shopping destination (DE-CTX-007).
 *
 * Advisory only. It stores the destination and makes it the product page's default for new
 * choices (the browsing location the product page already remembers). It never reads or writes
 * the cart, its lines, the cart customer context or a delivery selection.
 */
final class ShoppingDestinationEndpoint {

	/**
	 * @param \Closure(): bool $enabled
	 */
	public function __construct(
		private \Closure $enabled,
		private ShoppingDestinationStore $destination,
		private CustomerBrowsingLocationStore $browsing_store,
		private EmbedLocationPolicy $policy
	) {
	}

	public function register(): void {
		add_action( 'wp_ajax_' . EmbedNames::DESTINATION_ACTION, [ $this, 'handle' ] );
		add_action( 'wp_ajax_nopriv_' . EmbedNames::DESTINATION_ACTION, [ $this, 'handle' ] );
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
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, EmbedNames::DESTINATION_ACTION ) || ! ( $this->enabled )() ) {
			return self::failure( EmbedCopy::destination_save_failed() );
		}

		$location = EmbedLocationPolicy::from_request( $request );
		if ( ! $location->isPresent() ) {
			return self::failure( EmbedCopy::destination_needs_country() );
		}

		$kept = $this->destination->save( $location );
		if ( ! $kept instanceof MatchingLocation ) {
			return self::failure( EmbedCopy::destination_save_failed() );
		}

		// Seeds new choices: the product page pre-fills this location. Cart lines keep their own.
		if ( $this->policy->may_persist_browsing( $kept ) ) {
			$this->browsing_store->save( $kept );
		}

		return [
			'ok'   => true,
			'data' => [
				'label'    => $kept->publicLocalityLabel(),
				'location' => EmbedLocationPolicy::to_storage( $kept ),
				'message'  => EmbedCopy::destination_saved(),
			],
		];
	}

	/**
	 * @return array{ok: false, data: array{message: string}}
	 */
	private static function failure( string $message ): array {
		return [
			'ok'   => false,
			'data' => [ 'message' => $message ],
		];
	}
}
