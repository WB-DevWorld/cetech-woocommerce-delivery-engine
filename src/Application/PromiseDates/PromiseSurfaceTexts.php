<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseDates;

use CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult;
use CetechDeliveryEngine\Application\Selector\DeliveryEstimatePrecedence;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Application\Shipping\DeliveryGroupIdentity;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * The one source of the promised-window text on every customer surface (DE-PROMISE, authorization
 * decision 3): product page, cart, checkout (Classic and Blocks), thank-you page, My Account and
 * both email formats.
 *
 * - Before an order exists the window comes from PromiseDateProvider, asked at most once per
 *   distinct request (product, variation, Delivery Option, Delivery Area, profile, availability,
 *   quantity) per page request.
 * - A placed order shows only what FrozenOrderPromiseReader returns; it is never recomputed.
 * - Every text is produced by PromiseDateRangeFormatter, so the wording is identical everywhere.
 * - No promise (null provider result, unknown fact, provider failure) means the caller keeps the
 *   M2 duration text exactly as it is today. Store Pickup keeps its M2 readiness text.
 */
final class PromiseSurfaceTexts {

	/** @var \Closure(): bool */
	private \Closure $enabled;

	/** @var \Closure(): void */
	private \Closure $mark_uncacheable;

	/** @var \Closure(): \DateTimeImmutable */
	private \Closure $clock;

	private ?\DateTimeImmutable $at = null;

	private bool $marked_uncacheable = false;

	/** @var array<string, PromiseDisplay|null> */
	private array $promises = [];

	/** @var array<int, array<string, PromiseDisplay>> */
	private array $frozen = [];

	/** @var array<string, true> */
	private array $texts = [];

	/**
	 * @param callable(): bool                      $enabled          The `enable_promised_dates` switch.
	 * @param (callable(): void)|null               $mark_uncacheable Called when a date is placed in a page response (see PromisePageCacheGuard).
	 * @param (callable(): \DateTimeImmutable)|null $clock            Only for tests; defaults to the current time.
	 */
	public function __construct(
		callable $enabled,
		private PromiseDateProvider $provider,
		private PromiseDateRangeFormatter $formatter,
		private FrozenOrderPromiseReader $frozen_reader,
		private PromiseDateRequestFactory $requests,
		?callable $mark_uncacheable = null,
		?callable $clock = null
	) {
		$this->enabled          = \Closure::fromCallable( $enabled );
		$this->mark_uncacheable = null === $mark_uncacheable ? static function (): void {} : \Closure::fromCallable( $mark_uncacheable );
		$this->clock            = null === $clock
			? static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) )
			: \Closure::fromCallable( $clock );
	}

	public function enabled(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Product page: the Delivery card shows the promised window instead of the M2 duration when a
	 * rule applies; otherwise the option is returned unchanged.
	 */
	public function decorate_product_option( ProductDeliveryOption $option, ProductRuleResolutionResult $resolution ): ProductDeliveryOption {
		if ( ! $option->is_available || ! $this->enabled() ) {
			return $option;
		}

		$request = $this->requests->for_product_option( $option, $resolution, $this->at() );
		$text    = null === $request ? null : $this->text_for( $request );
		if ( null === $text ) {
			return $option;
		}

		$this->mark_page_uncacheable();

		return $option->withPromiseEstimate( DeliveryEstimatePrecedence::with_promise( $text, $option->estimate_text ), true );
	}

	/**
	 * Cart and checkout: the promised window for one captured Delivery line, or null.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public function text_for_cart_item( array $cart_item ): ?string {
		if ( ! $this->enabled() ) {
			return null;
		}

		$request = $this->requests->for_cart_item( $cart_item, $this->at() );

		return null === $request ? null : $this->text_for( $request );
	}

	/**
	 * Cart and checkout "Change" panel: the promised window for one alternative Delivery Option of
	 * a captured line, or null (the caller then keeps the alternative's M2 text). The alternative
	 * that is the line's current choice resolves to the same request, so it reads exactly like the
	 * line itself.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public function text_for_cart_alternative( array $cart_item, ProductDeliveryOption $option ): ?string {
		if ( ! $this->enabled() ) {
			return null;
		}

		$request = $this->requests->for_cart_alternative( $cart_item, $option, $this->at() );

		return null === $request ? null : $this->text_for( $request );
	}

	/**
	 * Placed order: the window frozen for this delivery group, or null (the caller then shows the
	 * order snapshot's own estimate). Never asks the provider.
	 */
	public function frozen_text( int $order_id, ?string $group_id, string $fulfilment_choice ): ?string {
		$group = trim( (string) $group_id );
		if ( $order_id < 1 || '' === $group || FulfilmentChoice::StorePickup->value === $fulfilment_choice || ! $this->enabled() ) {
			return null;
		}
		if ( DeliveryGroupIdentity::is_pickup_group( $group ) ) {
			return null;
		}

		$frozen  = $this->frozen_for_order( $order_id );
		$promise = $frozen[ $group ] ?? null;

		if ( null === $promise ) {
			// The order line may hold the group id without its runtime suffix; accept one unambiguous match.
			$base    = DeliveryGroupIdentity::stripRuntimeSuffix( $group ) ?? $group;
			$matches = [];
			foreach ( $frozen as $key => $candidate ) {
				if ( ( DeliveryGroupIdentity::stripRuntimeSuffix( (string) $key ) ?? (string) $key ) === $base ) {
					$matches[ wp_json_encode( $candidate->to_array() ) ] = $candidate;
				}
			}
			$promise = 1 === count( $matches ) ? reset( $matches ) : null;
		}

		return $promise instanceof PromiseDisplay ? $this->format( $promise ) : null;
	}

	/**
	 * The window for one request, memoized: one provider call per distinct request per page request.
	 */
	public function promise_for( PromiseDateRequest $request ): ?PromiseDisplay {
		if ( $request->is_pickup() || ! $this->enabled() ) {
			return null;
		}

		$key = implode(
			'|',
			[
				$request->product_id,
				$request->variation_id,
				$request->fulfilment_choice,
				(string) $request->delivery_offer_id,
				(string) $request->destination_zone_id,
				(string) $request->logistics_profile_id,
				(string) $request->fulfilment_availability,
				$request->quantity,
			]
		);

		if ( ! array_key_exists( $key, $this->promises ) ) {
			try {
				$promise = $this->provider->promise_for( $request );
			} catch ( \Throwable ) {
				$promise = null;
			}
			$this->promises[ $key ] = $promise instanceof PromiseDisplay ? $promise : null;
		}

		return $this->promises[ $key ];
	}

	public function text_for( PromiseDateRequest $request ): ?string {
		$promise = $this->promise_for( $request );

		return null === $promise ? null : $this->format( $promise );
	}

	/**
	 * True for a text this request produced from a promise, so a caller adds no
	 * "Estimated delivery:" prefix to it.
	 */
	public function is_promise_text( string $text ): bool {
		return isset( $this->texts[ trim( $text ) ] );
	}

	private function format( PromiseDisplay $promise ): ?string {
		try {
			$text = trim( $this->formatter->format( $promise ) );
		} catch ( \Throwable ) {
			return null;
		}

		if ( '' === $text ) {
			return null;
		}

		$this->texts[ $text ] = true;

		return $text;
	}

	/**
	 * @return array<string, PromiseDisplay>
	 */
	private function frozen_for_order( int $order_id ): array {
		if ( ! array_key_exists( $order_id, $this->frozen ) ) {
			$valid = [];
			try {
				foreach ( $this->frozen_reader->for_order( $order_id ) as $group_id => $promise ) {
					if ( is_string( $group_id ) && '' !== $group_id && $promise instanceof PromiseDisplay ) {
						$valid[ $group_id ] = $promise;
					}
				}
			} catch ( \Throwable ) {
				$valid = [];
			}
			$this->frozen[ $order_id ] = $valid;
		}

		return $this->frozen[ $order_id ];
	}

	private function at(): \DateTimeImmutable {
		if ( null === $this->at ) {
			$this->at = ( $this->clock )();
		}

		return $this->at;
	}

	private function mark_page_uncacheable(): void {
		if ( $this->marked_uncacheable ) {
			return;
		}
		$this->marked_uncacheable = true;
		try {
			( $this->mark_uncacheable )();
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- a cache hint never breaks the page.
		}
	}
}
