<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\RateQuote;

/**
 * What the price rules of a Delivery Charge are checked against.
 *
 * Without an order amount the amount rules do not apply; the order-by time always does.
 */
final class PriceRuleContext {

	private function __construct(
		public readonly bool $applies,
		public readonly ?string $order_amount,
		public readonly bool $enforce_minimum,
		public readonly ?\DateTimeImmutable $at,
		public readonly bool $any_day = false,
		public readonly bool $keeps_closed = false
	) {
	}

	/**
	 * The time and the day never close an option here: it keeps its price and arrives on a later day.
	 * For whatever the customer has already chosen, so that no hour, Sunday or holiday stops an order.
	 */
	public function with_closed_options(): self {
		return new self( $this->applies, $this->order_amount, $this->enforce_minimum, $this->at, $this->any_day, true );
	}

	/** @param \DateTimeImmutable|null $at Shop local time. Default: when this request started. */
	public static function for_order( ?string $order_amount, ?\DateTimeImmutable $at = null ): self {
		return new self( true, $order_amount, true, $at );
	}

	/** At this time of an ordinary day: whether delivery can arrive on the very day of $at is not asked. */
	public static function on_any_day( ?string $order_amount, \DateTimeImmutable $at ): self {
		return new self( true, $order_amount, true, $at, true );
	}

	/** While still shopping, an order below the minimum keeps its price, so the customer can add more. */
	public static function while_shopping( ?string $order_amount ): self {
		return new self( true, $order_amount, false, null );
	}

	/** Asks only whether a place has a delivery price at all. */
	public static function ignored(): self {
		return new self( false, null, false, null );
	}

	/** One moment for the whole request, so a price cannot change between two checks of one order. */
	public static function request_time(): \DateTimeImmutable {
		$started = (int) ( $_SERVER['REQUEST_TIME'] ?? 0 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$zone    = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );

		return ( new \DateTimeImmutable( '@' . ( $started > 0 ? $started : time() ) ) )->setTimezone( $zone );
	}
}
