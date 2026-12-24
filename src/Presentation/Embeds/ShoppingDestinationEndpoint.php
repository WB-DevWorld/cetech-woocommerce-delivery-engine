<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Support\StorefrontRequestCheck;

/**
 * AJAX: save the site-wide shopping destination (DE-CTX-007), and read it back.
 *
 * Advisory only. It stores the destination and makes it the product page's default for new
 * choices (the browsing location the product page already remembers). It never reads or writes
 * the cart, its lines, the cart customer context or a delivery selection.
 *
 * The read (Gate A 2.12) lets page HTML stay the same for every visitor: the embeds script asks
 * here for the shopper's destination and the location new choices start from, and shows them.
 * Matching-level geography only, never a street address.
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
		add_action( 'wp_ajax_' . EmbedNames::CONTEXT_ACTION, [ $this, 'handle_read' ] );
		add_action( 'wp_ajax_nopriv_' . EmbedNames::CONTEXT_ACTION, [ $this, 'handle_read' ] );
	}

	public function handle_read(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read() verifies the nonce.
		$result = $this->read( wp_unslash( $_POST ) );
		if ( $result['ok'] ) {
			wp_send_json_success( $result['data'] );
		}

		wp_send_json_error( $result['data'], 400 );
	}

	/**
	 * The shopper's own destination and the location new choices start from (the browsing
	 * location, else the destination). Writes nothing.
	 *
	 * @param array<string, mixed> $request Unslashed request fields.
	 *
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	public function read( array $request ): array {
		$nonce = isset( $request['nonce'] ) && is_string( $request['nonce'] ) ? sanitize_text_field( $request['nonce'] ) : '';
		if ( ! StorefrontRequestCheck::passes( $nonce, EmbedNames::CONTEXT_ACTION ) || ! ( $this->enabled )() ) {
			return self::failure( '' );
		}

		$destination = $this->destination->get();
		$browsing    = $this->browsing_store->get();
		$start       = $browsing instanceof MatchingLocation && $browsing->isPresent() ? $browsing : $destination;

		return [
			'ok'   => true,
			'data' => [
				'destination' => $destination instanceof MatchingLocation
					? [
						'label'    => $destination->publicLocalityLabel(),
						'location' => EmbedLocationPolicy::to_storage( $destination ),
					]
					: null,
				'location'    => $start instanceof MatchingLocation ? EmbedLocationPolicy::to_storage( $start ) : null,
			],
		];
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
		if ( ! StorefrontRequestCheck::passes( $nonce, EmbedNames::DESTINATION_ACTION ) || ! ( $this->enabled )() ) {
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
