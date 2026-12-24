<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Pickup;

use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * The bridge from the option builder, the checkout checks and the static customer copy helpers to
 * PickupScheduleTexts.
 *
 * PickupScheduleModule installs the texts only while `enable_pickup_schedule` is on. While nothing
 * is installed every method answers null, and each caller keeps what it did before.
 */
final class PickupScheduleSurfaces {

	/** @var (\Closure(): PickupScheduleTexts)|null */
	private static ?\Closure $texts = null;

	/** @var (\Closure(): bool)|null */
	private static ?\Closure $page_cacheable = null;

	private function __construct() {
	}

	/**
	 * @param (callable(): PickupScheduleTexts)|null $texts          Null turns pickup schedules off everywhere.
	 * @param (callable(): bool)|null                $page_cacheable True when a page cache may store the current response.
	 */
	public static function install( ?callable $texts, ?callable $page_cacheable = null ): void {
		self::$texts          = null === $texts ? null : \Closure::fromCallable( $texts );
		self::$page_cacheable = null === $page_cacheable ? null : \Closure::fromCallable( $page_cacheable );
	}

	public static function active(): bool {
		return null !== self::$texts;
	}

	/**
	 * For the option builder: why this location cannot be chosen now, or null.
	 *
	 * A response that a page cache may store says nothing, because "taken" or "closed" would still be
	 * shown hours later. Adding to the cart, the cart and the checkout always check.
	 *
	 * @param array<string, mixed> $location A pickup location row.
	 */
	public static function unavailable_reason( array $location ): ?string {
		if ( null === self::$texts || ( null !== self::$page_cacheable && ( self::$page_cacheable )() ) ) {
			return null;
		}

		return ( self::$texts )()->unavailable_reason( (int) ( $location['id'] ?? 0 ), self::name( (string) ( $location['location_name'] ?? '' ) ) );
	}

	/**
	 * When a product has no option left: the reason of a closed or fully booked location, or null.
	 *
	 * @param list<ProductDeliveryOption> $options
	 */
	public static function reason_among( array $options ): ?string {
		foreach ( $options as $option ) {
			if ( ! $option->is_available && null !== $option->pickup_location_id
				&& self::unavailable_reason( [ 'id' => $option->pickup_location_id, 'location_name' => $option->pickup_location_label ] ) === $option->unavailable_reason ) {
				return $option->unavailable_reason;
			}
		}

		return null;
	}

	/** @param array<string, mixed> $cart_item */
	public static function planned_for_cart_item( array $cart_item ): ?string {
		$id = null === self::$texts ? null : PickupScheduleTexts::cart_item_location( $cart_item );

		return null === $id ? null : ( self::$texts )()->planned_for( $id );
	}

	public static function planned_for_alternative( ?int $location_id ): ?string {
		return null === self::$texts || null === $location_id ? null : ( self::$texts )()->planned_for_alternative( $location_id );
	}

	/**
	 * Why a cart line's pickup location cannot take the order now, or null.
	 *
	 * @param array<string, mixed>       $cart_item
	 * @param array<string, string|null> $summary   The line's captured summary, which names the location.
	 */
	public static function unavailable_for_cart_item( array $cart_item, array $summary ): ?string {
		$id     = null === self::$texts ? null : PickupScheduleTexts::cart_item_location( $cart_item );
		$reason = null === $id ? null : ( self::$texts )()->unavailable_reason( $id, self::name( (string) ( $summary['pickup_location_label'] ?? '' ) ) );

		return null === $reason ? null : $reason . ' ' . __( 'Choose another option in your cart. You do not need to remove the product.', 'cetech-woocommerce-delivery-engine' );
	}

	/** A placed order: the day it holds at this location, or null. Shown whether or not the switch is on. */
	public static function order_text( int $order_id, ?int $location_id, string $fulfilment_choice ): ?string {
		if ( null === $location_id || $order_id < 1 || FulfilmentChoice::StorePickup->value !== $fulfilment_choice || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		$day   = $order instanceof \WC_Order ? ( OrderCollectionDays::read( $order )[ $location_id ] ?? null ) : null;

		return null === $day ? null : PickupScheduleTexts::planned( $day );
	}

	public static function name( string $name ): string {
		$name = trim( $name );

		return '' !== $name ? $name : __( 'this pickup location', 'cetech-woocommerce-delivery-engine' );
	}
}
