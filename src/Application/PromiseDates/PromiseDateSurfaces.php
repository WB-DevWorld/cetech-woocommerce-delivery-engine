<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseDates;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionSessionData;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleContext;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * The bridge from the static customer copy helpers (CustomerStorefrontCopy,
 * DeliveryPresentationLabels, BlocksPublicPayload) and the order summary to PromiseSurfaceTexts.
 *
 * PromiseDatesModule installs the texts only while `enable_promised_dates` is on. While nothing is
 * installed every method here returns its input unchanged, so each surface prints exactly the M2
 * text it printed before M3.
 *
 * The cart-line scope serves helpers that receive a line's summary but not the line itself (the
 * Classic cart line and the cart item data rows): PromiseCartLineScope opens it just before those
 * WooCommerce hooks run for a line and closes it just after.
 *
 * A Store Pickup line takes its text from PickupScheduleSurfaces instead, under its own switch: the
 * planned collection day, where the location's schedule gives one.
 */
final class PromiseDateSurfaces {

	/** Key of a day that is only known to be later than the day of the order. */
	public const LATER = 'later';

	private static ?PromiseSurfaceTexts $texts = null;

	/** @var (\Closure(): PromiseSurfaceTexts)|null */
	private static ?\Closure $factory = null;

	/** @var array<string, mixed>|null */
	private static ?array $cart_line = null;

	/** @var (\Closure(array<string, mixed>, ?ProductDeliveryOption): ?bool)|null */
	private static ?\Closure $closed_today = null;

	private static ?MatchingLocation $asked = null;

	private function __construct() {
	}

	/**
	 * @param PromiseSurfaceTexts|(callable(): PromiseSurfaceTexts)|null $texts Null switches every surface back to the M2 text.
	 */
	public static function install( PromiseSurfaceTexts|callable|null $texts ): void {
		self::$cart_line = null;
		if ( $texts instanceof PromiseSurfaceTexts || null === $texts ) {
			self::$texts   = $texts;
			self::$factory = null;

			return;
		}

		self::$texts   = null;
		self::$factory = \Closure::fromCallable( $texts );
	}

	/**
	 * For options without a promised date. Works with `enable_promised_dates` off too.
	 *
	 * @param (callable(array<string, mixed>, ?ProductDeliveryOption): ?bool)|null $closed_today Whether today is over for the option of a cart line, or for another option of that line. Null: no price for that place.
	 */
	public static function install_closed_today( ?callable $closed_today ): void {
		self::$closed_today = null === $closed_today ? null : \Closure::fromCallable( $closed_today );
	}

	/**
	 * The place a shopper asks product options for in this request. The dates and the price then count
	 * for the same place, also when it is not remembered, as with a typed town.
	 */
	public static function asked_for( ?MatchingLocation $location ): void {
		self::$asked = $location;
	}

	public static function asked_location(): ?MatchingLocation {
		return self::$asked;
	}

	/** Replaces an estimate such as "Today" when an option without a promised date is closed for today. Names the day, because orders and emails keep it. */
	public static function next_delivery_day(): string {
		$at  = PriceRuleContext::request_time();
		$day = function_exists( 'wp_date' ) ? (string) wp_date( 'D j M', $at->getTimestamp(), $at->getTimezone() ) : $at->format( 'D j M' );

		/* translators: %s: the day of the order, such as "Fri 8 Jan" */
		return sprintf( __( 'Next delivery day after %s', 'cetech-woocommerce-delivery-engine' ), $day );
	}

	/**
	 * What the customer was told about the day, to notice when it moves: `from/to` or `later` => text.
	 *
	 * @param array<mixed> $cart_items
	 *
	 * @return array<string, string>
	 */
	public static function dates_for_cart_items( array $cart_items ): array {
		$dates = self::current()?->dates_for_cart_items( $cart_items ) ?? [];

		foreach ( [] === $dates ? $cart_items : [] as $cart_item ) {
			if ( is_array( $cart_item ) && self::is_closed_today( $cart_item ) ) {
				return [ self::LATER => self::next_delivery_day() ];
			}
		}

		return $dates;
	}

	/** @param array<string, mixed> $cart_item */
	private static function is_closed_today( array $cart_item, ?ProductDeliveryOption $alternative = null ): bool {
		return true === self::closed_today_state( $cart_item, $alternative );
	}

	/** @param array<string, mixed> $cart_item */
	private static function closed_today_state( array $cart_item, ?ProductDeliveryOption $alternative ): ?bool {
		try {
			return null === self::$closed_today ? null : ( self::$closed_today )( $cart_item, $alternative );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * The options a cart line may be changed to. As on the product page, an option that is over for today
	 * is left out while another delivery is open. The option the line already has always stays.
	 *
	 * @param array<string, mixed>        $cart_item
	 * @param list<ProductDeliveryOption> $options
	 *
	 * @return list<ProductDeliveryOption>
	 */
	public static function open_for_cart_line( array $cart_item, array $options, string $chosen_key = '' ): array {
		if ( null === self::$closed_today || count( $options ) < 2 ) {
			return $options;
		}

		$open = false;
		$kept = [];

		foreach ( $options as $option ) {
			$state = FulfilmentChoice::Delivery->value === $option->fulfilment_choice && null !== $option->delivery_offer_id ? self::closed_today_state( $cart_item, $option ) : null;
			$open  = $open || false === $state;

			if ( true !== $state || $option->display_key === $chosen_key ) {
				$kept[] = $option;
			}
		}

		return $open ? $kept : $options;
	}

	public static function current(): ?PromiseSurfaceTexts {
		if ( null === self::$texts && null !== self::$factory ) {
			$factory       = self::$factory;
			self::$factory = null;
			try {
				$texts = $factory();
			} catch ( \Throwable ) {
				$texts = null;
			}
			self::$texts = $texts instanceof PromiseSurfaceTexts ? $texts : null;
		}

		return null !== self::$texts && self::$texts->enabled() ? self::$texts : null;
	}

	/**
	 * The summary of one cart line with the promised window in place of its M2 estimate, or the
	 * summary unchanged when no promise applies.
	 *
	 * @param array<string, mixed>       $cart_item
	 * @param array<string, string|null> $summary
	 *
	 * @return array<string, string|null>
	 */
	public static function summary_for_cart_item( array $cart_item, array $summary ): array {
		$planned = PickupScheduleSurfaces::planned_for_cart_item( $cart_item );
		if ( null !== $planned ) {
			$summary['estimate_text'] = $planned;

			return $summary;
		}

		$promise = self::current()?->text_for_cart_item( $cart_item );
		if ( null === $promise && self::is_closed_today( $cart_item ) ) {
			$promise = self::next_delivery_day();
		}
		if ( null === $promise ) {
			return $summary;
		}

		$summary['estimate_text'] = $promise;

		return $summary;
	}

	/**
	 * The promised window for one alternative Delivery Option in a cart line's "Change" panel, or
	 * null when nothing is installed or no promise applies (the panel then prints its M2 text).
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public static function text_for_cart_alternative( array $cart_item, ProductDeliveryOption $option ): ?string {
		$planned = PickupScheduleSurfaces::planned_for_alternative( $option->pickup_location_id );
		if ( null !== $planned ) {
			return $planned;
		}

		$text = self::current()?->text_for_cart_alternative( $cart_item, $option );

		return null === $text && null !== $option->delivery_offer_id && self::is_closed_today( $cart_item, $option ) ? self::next_delivery_day() : $text;
	}

	/**
	 * @param array<string, mixed> $cart_item
	 */
	public static function enter_cart_line( array $cart_item ): void {
		self::$cart_line = PickupScheduleSurfaces::active() || null !== self::$closed_today || null !== self::current() ? $cart_item : null;
	}

	public static function leave_cart_line(): void {
		self::$cart_line = null;
	}

	/**
	 * Inside an open cart-line scope, the given summary gets that line's promised window, but only
	 * when it is that line's own summary (same option label and same M2 estimate). Outside a scope
	 * the summary is returned unchanged.
	 *
	 * @param array<string, string|null> $summary
	 *
	 * @return array<string, string|null>
	 */
	public static function scoped_summary( array $summary ): array {
		$line = self::$cart_line;
		if ( null === $line ) {
			return $summary;
		}

		$own = CartDeliverySelectionSessionData::normalizeSummary( $line[ CartDeliverySelectionCapture::CART_SUMMARY_KEY ] ?? null );
		if ( null === $own ) {
			return $summary;
		}

		foreach ( [ 'delivery_offer_public_label', 'estimate_text' ] as $field ) {
			if ( trim( (string) ( $own[ $field ] ?? '' ) ) !== trim( (string) ( $summary[ $field ] ?? '' ) ) ) {
				return $summary;
			}
		}

		return self::summary_for_cart_item( $line, $summary );
	}

	public static function is_promise_text( string $text ): bool {
		$texts = self::current();

		return null !== $texts && $texts->is_promise_text( $text );
	}
}
