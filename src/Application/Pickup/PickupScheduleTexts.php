<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Pickup;

use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\Pickup\PickupAvailability;
use CetechDeliveryEngine\Domain\Pickup\PickupCollectionDay;
use CetechDeliveryEngine\Domain\Pickup\PickupRefusal;

/**
 * The customer wording for pickup schedules, on every surface.
 *
 * A planned day is never worded as "ready": only staff can say an order is ready to collect.
 * A page never fails because a schedule could not be read; it then shows what it showed before
 * schedules existed, and the order itself is still checked before payment.
 */
final class PickupScheduleTexts {

	private \Closure $read_shown;
	private \Closure $write_shown;

	/**
	 * @param callable(): array<int, string>     $read_shown  The collection day this customer last saw per location.
	 * @param callable(array<int, string>): void $write_shown
	 */
	public function __construct( private readonly PickupScheduleService $schedules, callable $read_shown, callable $write_shown ) {
		$this->read_shown  = \Closure::fromCallable( $read_shown );
		$this->write_shown = \Closure::fromCallable( $write_shown );
	}

	/** Why a customer cannot choose this location now, or null when they can. */
	public function unavailable_reason( int $location_id, string $name ): ?string {
		$state = $this->availability( $location_id )->state;

		return PickupAvailability::OPEN === $state ? null : self::reason( $state, $name );
	}

	/**
	 * Cart and checkout: the planned day, or null to keep the location's readiness text. The day is
	 * remembered, so the customer is asked again if it is gone by the time they place the order.
	 */
	public function planned_for( int $location_id ): ?string {
		$day   = $this->availability( $location_id )->day;
		$shown = $this->shown_days();
		if ( ( $shown[ $location_id ] ?? null ) !== $day?->date ) {
			unset( $shown[ $location_id ] );
			if ( null !== $day ) {
				$shown[ $location_id ] = $day->date;
			}
			( $this->write_shown )( $shown );
		}

		return null === $day ? null : self::planned( $day );
	}

	/** The planned day for a location the customer could switch to; not remembered, because it is not their choice yet. */
	public function planned_for_alternative( int $location_id ): ?string {
		$day = $this->availability( $location_id )->day;

		return null === $day ? null : self::planned( $day );
	}

	/**
	 * Product page: the same day as the cart, or null to keep the location's readiness text.
	 *
	 * @param bool $may_be_stored A page cache may show this page for hours, so it can't name a day.
	 */
	public function on_product_page( int $location_id, bool $may_be_stored ): ?string {
		if ( ! $may_be_stored ) {
			return $this->planned_for_alternative( $location_id );
		}
		$availability = $this->availability( $location_id );

		// A full or closed location is not named as such here, but its readiness text would be wrong too.
		return PickupAvailability::OPEN === $availability->state && null === $availability->day
			? null
			: __( 'Collection day shown in the cart', 'cetech-woocommerce-delivery-engine' );
	}

	/** @return array<int, string> */
	public function shown_days(): array {
		return array_filter( ( $this->read_shown )(), 'is_string' );
	}

	/** What the customer reads when their order was not placed because of a pickup location. */
	public function refusal( PickupRefusal $refusal, string $name ): string {
		if ( PickupRefusal::CHANGED !== $refusal->reason || null === $refusal->day ) {
			return self::reason( $refusal->reason, $name ) . ' ' . __( 'Your order has not been placed. Choose another option in your cart.', 'cetech-woocommerce-delivery-engine' );
		}
		( $this->write_shown )( [ $refusal->location_id => $refusal->day->date ] + $this->shown_days() );

		return sprintf(
			/* translators: 1: pickup location name, 2: a day and opening hours, such as "Tue 2 Dec, 09:00–17:00". */
			__( 'The collection day you saw at %1$s has just been taken. The next one is %2$s. Your order has not been placed. If that day suits you, place the order again.', 'cetech-woocommerce-delivery-engine' ),
			$name,
			self::day( $refusal->day )
		);
	}

	public static function planned( PickupCollectionDay $day ): string {
		/* translators: %s: a day and opening hours, such as "Tue 2 Dec, 09:00–17:00". */
		return sprintf( __( 'Planned for %s', 'cetech-woocommerce-delivery-engine' ), self::day( $day ) );
	}

	/** True for a text made by planned(), which must not be labelled as "ready". */
	public static function is_planned( string $text ): bool {
		/* translators: %s: a day and opening hours, such as "Tue 2 Dec, 09:00–17:00". */
		[ $before, $after ] = explode( '%s', __( 'Planned for %s', 'cetech-woocommerce-delivery-engine' ), 2 ) + [ '', '' ];

		return '' !== $before . $after && str_starts_with( $text, $before ) && str_ends_with( $text, $after );
	}

	public static function day( PickupCollectionDay $day ): string {
		$zone  = new \DateTimeZone( $day->timezone );
		$noon  = new \DateTimeImmutable( $day->date . ' 12:00', $zone );
		$date  = self::format( $noon, 'D j M' . ( $noon->format( 'Y' ) === ( new \DateTimeImmutable( 'now', $zone ) )->format( 'Y' ) ? '' : ' Y' ) );
		if ( null === $day->opens ) {
			return $date;
		}
		$time = (string) get_option( 'time_format', 'H:i' );

		return sprintf(
			/* translators: 1: day, 2: opening time, 3: closing time. */
			__( '%1$s, %2$s–%3$s', 'cetech-woocommerce-delivery-engine' ),
			$date,
			self::format( new \DateTimeImmutable( $day->date . ' ' . $day->opens, $zone ), $time ),
			self::format( new \DateTimeImmutable( $day->date . ' ' . $day->closes, $zone ), $time )
		);
	}

	/**
	 * The Pickup Location a cart line is collected from, or null for any other line.
	 *
	 * A line without the customer context is answered null as well: its order would not record the
	 * location, so no day could be held for it and none may be shown.
	 */
	public static function cart_item_location( array $cart_item ): ?int {
		$context = CustomerCartContext::fromCartItem( $cart_item );

		return $context instanceof CustomerCartContext && $context->isPickupComplete() ? $context->pickup_location_id : null;
	}

	private function availability( int $location_id ): PickupAvailability {
		try {
			return $this->schedules->availability( $location_id );
		} catch ( \Throwable ) {
			return PickupAvailability::unknown();
		}
	}

	private static function reason( string $state, string $name ): string {
		return sprintf(
			PickupAvailability::FULL === $state
				/* translators: %s: pickup location name. */
				? __( 'Every collection day at %s is taken at the moment.', 'cetech-woocommerce-delivery-engine' )
				/* translators: %s: pickup location name. */
				: __( '%s is closed for collection at the moment.', 'cetech-woocommerce-delivery-engine' ),
			$name
		);
	}

	private static function format( \DateTimeImmutable $at, string $pattern ): string {
		$text = function_exists( 'wp_date' ) ? wp_date( $pattern, $at->getTimestamp(), $at->getTimezone() ) : false;

		return is_string( $text ) && '' !== $text ? $text : $at->format( $pattern );
	}
}
