<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseDates;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionSessionData;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;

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

	private static ?PromiseSurfaceTexts $texts = null;

	/** @var (\Closure(): PromiseSurfaceTexts)|null */
	private static ?\Closure $factory = null;

	/** @var array<string, mixed>|null */
	private static ?array $cart_line = null;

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

		$texts = self::current();
		if ( null === $texts ) {
			return $summary;
		}

		$promise = $texts->text_for_cart_item( $cart_item );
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

		$texts = self::current();

		return null === $texts ? null : $texts->text_for_cart_alternative( $cart_item, $option );
	}

	/**
	 * @param array<string, mixed> $cart_item
	 */
	public static function enter_cart_line( array $cart_item ): void {
		self::$cart_line = PickupScheduleSurfaces::active() || null !== self::current() ? $cart_item : null;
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
