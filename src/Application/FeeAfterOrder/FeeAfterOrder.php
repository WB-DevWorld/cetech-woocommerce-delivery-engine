<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\FeeAfterOrder;

/**
 * The bridge from the price, checkout and shipment code to "delivery fee agreed after the order".
 *
 * FeeAfterOrderModule installs the rule only while the switch is on. Without it nothing is ever
 * offered without a price, as before. Orders already placed this way are recognised by their
 * shipping line, whether the switch is still on or not.
 */
final class FeeAfterOrder {

	/** On the WooCommerce rate, and copied by WooCommerce to the order's shipping line. */
	public const RATE_META_KEY = 'cetech_de_fee_after_order';

	public const RATE_META_VALUE = 'yes';

	/** @var (\Closure(int, array<string, mixed>): bool)|null */
	private static ?\Closure $rule = null;

	/** @var (\Closure(): list<string>)|null */
	private static ?\Closure $countries = null;

	private function __construct() {
	}

	/**
	 * @param (callable(int, array<string, mixed>): bool)|null $rule      Null turns it off everywhere.
	 * @param (callable(): list<string>)|null                  $countries Where the rule can say yes.
	 */
	public static function install( ?callable $rule, ?callable $countries = null ): void {
		self::$rule      = null === $rule ? null : \Closure::fromCallable( $rule );
		self::$countries = null === $rule || null === $countries ? null : \Closure::fromCallable( $countries );
	}

	/** @return list<string> ISO-2 codes where a place without a price can be ordered for. */
	public static function countries(): array {
		return null === self::$countries ? [] : ( self::$countries )();
	}

	public static function active(): bool {
		return null !== self::$rule;
	}

	/**
	 * Ask this only after every matched Delivery Area answered "no matching rate card", or none
	 * matched. Any other refusal must stay a refusal.
	 *
	 * @param array<string, mixed> $destination
	 */
	public static function covers( int $offer_id, array $destination ): bool {
		return null !== self::$rule && $offer_id > 0 && ( self::$rule )( $offer_id, $destination );
	}

	/** @param object $shipping_line A WooCommerce order shipping item. */
	public static function is_marked( object $shipping_line ): bool {
		return method_exists( $shipping_line, 'get_meta' ) && self::RATE_META_VALUE === $shipping_line->get_meta( self::RATE_META_KEY, true );
	}

	/** @param object $rate A WooCommerce shipping rate, before there is an order. */
	public static function is_marked_rate( object $rate ): bool {
		$meta = method_exists( $rate, 'get_meta_data' ) ? $rate->get_meta_data() : [];

		return is_array( $meta ) && self::RATE_META_VALUE === ( $meta[ self::RATE_META_KEY ] ?? null );
	}

	/** Stands where the price of a delivery option stands. */
	public static function price_text(): string {
		return __( 'delivery fee agreed after your order', 'cetech-woocommerce-delivery-engine' );
	}

	/** What the customer reads before ordering. It has to say everything they agree to. */
	public static function explanation(): string {
		$text = __( 'This order is for your products only. We then tell you the delivery fee, and you accept it or collect your order instead.', 'cetech-woocommerce-delivery-engine' );
		$rule = FeeAfterOrderSettings::load()->decline_rule->customer_text();

		return '' === $rule ? $text : $text . ' ' . $rule;
	}

	public static function rate_label( string $label ): string {
		return sprintf(
			/* translators: %s: delivery name, such as "Delivery to Tamale" */
			__( '%s (fee agreed after your order)', 'cetech-woocommerce-delivery-engine' ),
			$label
		);
	}
}
