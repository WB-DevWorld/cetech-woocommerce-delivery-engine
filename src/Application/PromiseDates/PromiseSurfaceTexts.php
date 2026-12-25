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
 * - Product pages stay page-cacheable (Gate A follow-up 2.12): a product-page response that a page
 *   cache may store (WP Rocket on staging) never carries a date. The promised window reaches the
 *   product page only in the selector's AJAX option payloads (variation and matching-location
 *   endpoints), which are never page-cached. Cart, checkout, thank-you, My Account and emails are
 *   not page-cached and keep server rendering.
 */
final class PromiseSurfaceTexts {

	/** @var \Closure(): bool */
	private \Closure $enabled;

	/** @var \Closure(): bool */
	private \Closure $page_cacheable;

	/** @var \Closure(): \DateTimeImmutable */
	private \Closure $clock;

	/** @var \Closure(?int): bool */
	private \Closure $from_payment;

	/** @var \Closure(int): bool */
	private \Closure $awaits_payment;

	private ?\DateTimeImmutable $at = null;

	/** @var array<string, PromiseDisplay|null> */
	private array $promises = [];

	/** @var array<int, array<string, PromiseDisplay>> */
	private array $frozen = [];

	/** @var array<string, true> */
	private array $texts = [];

	/**
	 * @param callable(): bool                      $enabled          The `enable_promised_dates` switch.
	 * @param (callable(): bool)|null               $page_cacheable   True when the current response may be stored by a page cache (see PromisePageCacheGuard); null means never.
	 * @param (callable(): \DateTimeImmutable)|null $clock            Only for tests; defaults to the current time.
	 * @param (callable(?int): bool)|null           $from_payment     Whether the date of this Delivery Option counts from the payment; null means never.
	 * @param (callable(int): bool)|null            $awaits_payment   Whether this order still waits for its payment.
	 */
	public function __construct(
		callable $enabled,
		private PromiseDateProvider $provider,
		private PromiseDateRangeFormatter $formatter,
		private FrozenOrderPromiseReader $frozen_reader,
		private PromiseDateRequestFactory $requests,
		?callable $page_cacheable = null,
		?callable $clock = null,
		?callable $from_payment = null,
		?callable $awaits_payment = null
	) {
		$this->enabled          = \Closure::fromCallable( $enabled );
		$this->page_cacheable   = null === $page_cacheable ? static fn (): bool => false : \Closure::fromCallable( $page_cacheable );
		$this->clock            = null === $clock
			? static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) )
			: \Closure::fromCallable( $clock );
		$this->from_payment     = \Closure::fromCallable( $from_payment ?? static fn ( ?int $option ): bool => false );
		$this->awaits_payment   = \Closure::fromCallable( $awaits_payment ?? static fn ( int $order_id ): bool => false );
	}

	public function enabled(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Product page: in the selector's AJAX option payloads the Delivery card shows the promised
	 * window instead of the M2 duration when a rule applies. A response a page cache may store (the
	 * product page HTML, an embed on any page) keeps the M2 text and asks nothing, so it stays
	 * cacheable and never serves a stale date. Otherwise the option is returned unchanged.
	 */
	public function decorate_product_option( ProductDeliveryOption $option, ProductRuleResolutionResult $resolution ): ProductDeliveryOption {
		if ( ! $option->is_available || ! $this->enabled() || $this->page_cacheable() ) {
			return $option;
		}

		$request = $this->requests->for_product_option( $option, $resolution, $this->at() );
		$text    = null === $request ? null : $this->text_for( $request );
		if ( null === $text ) {
			return $option;
		}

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

		return null === $request ? null : $this->with_payment_condition( $this->text_for( $request ), $request->delivery_offer_id );
	}

	/**
	 * The promised windows of cart lines, to tell whether a date moved: `from/to` => customer text.
	 *
	 * @param array<mixed> $cart_items
	 *
	 * @return array<string, string>
	 */
	public function dates_for_cart_items( array $cart_items ): array {
		$dates = [];

		foreach ( $this->enabled() ? $cart_items : [] as $cart_item ) {
			$request = is_array( $cart_item ) ? $this->requests->for_cart_item( $cart_item, $this->at() ) : null;
			$promise = null === $request ? null : $this->promise_for( $request );
			$text    = null === $promise ? null : $this->format( $promise );

			if ( null !== $text ) {
				$dates[ $promise->from_date . '/' . $promise->to_date ] = $text;
			}
		}

		ksort( $dates, SORT_STRING );

		return $dates;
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

		return null === $request ? null : $this->with_payment_condition( $this->text_for( $request ), $request->delivery_offer_id );
	}

	/**
	 * Placed order: the window frozen for this delivery group, or null (the caller then shows the
	 * order snapshot's own estimate). Never asks the provider.
	 */
	public function frozen_text( int $order_id, ?string $group_id, string $fulfilment_choice, ?int $delivery_option_id = null ): ?string {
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

		$text = $promise instanceof PromiseDisplay ? $this->format( $promise ) : null;

		return null !== $text && $this->awaits_payment( $order_id ) ? $this->with_payment_condition( $text, $delivery_option_id ) : $text;
	}

	/** Says that the date can still move, for a Delivery Option whose date counts from the payment. */
	private function with_payment_condition( ?string $text, ?int $delivery_option_id ): ?string {
		try {
			if ( null === $text || true !== ( $this->from_payment )( $delivery_option_id ) ) {
				return $text;
			}
		} catch ( \Throwable ) {
			return $text;
		}

		/* translators: %s: a promised date, such as "Delivery on Mon 11 Jan" */
		$text = sprintf( __( '%s (counts from when your payment is confirmed)', 'cetech-woocommerce-delivery-engine' ), $text );

		$this->texts[ $text ] = true;

		return $text;
	}

	private function awaits_payment( int $order_id ): bool {
		try {
			return true === ( $this->awaits_payment )( $order_id );
		} catch ( \Throwable ) {
			return false;
		}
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

	/**
	 * A failing check counts as cacheable: when in doubt no date goes into the HTML.
	 */
	private function page_cacheable(): bool {
		try {
			return false !== ( $this->page_cacheable )();
		} catch ( \Throwable ) {
			return true;
		}
	}
}
