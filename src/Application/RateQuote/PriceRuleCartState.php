<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\RateQuote;

use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Domain\RateCard\PriceRuleSource;

/**
 * What can move a delivery price through the price rules while a package stays the same.
 *
 * WooCommerce keeps each package's rates until the package changes. With this on the package, the
 * rates are worked out again when the order amount changes or a rule's time passes.
 */
final class PriceRuleCartState {

	public const PACKAGE_KEY = 'cetech_de_price_rules';

	public function __construct( private PriceRuleSource $source ) {
	}

	public function has_rules(): bool {
		return [] !== $this->source->all();
	}

	/** Whether any charge can close its option for the rest of a day. */
	public function can_close(): bool {
		foreach ( $this->source->all() as $rules ) {
			$rules = PriceRules::from_array( is_array( $rules ) ? $rules : [] );

			if ( null !== $rules->same_day_only || ( null !== $rules->order_by_time && null === $rules->late_amount ) ) {
				return true;
			}
		}

		return false;
	}

	/** @return array{order_amount: ?string, times_passed: int, day?: string, parcel?: string}|null Null when no charge has rules. */
	public function package_state(): ?array {
		if ( ! $this->has_rules() ) {
			return null;
		}

		$at    = PriceRuleContext::request_time();
		$now   = $at->format( 'H:i' );
		$times = [];
		$days  = false;
		$steps = false;

		foreach ( $this->source->all() as $rules ) {
			$rules = is_array( $rules ) ? PriceRules::from_array( $rules ) : PriceRules::none();
			$days  = $days || null !== $rules->same_day_only;
			$steps = $steps || $rules->has_steps();

			foreach ( $rules->times() as $time ) {
				$times[ $time ] = $now >= $time;
			}
		}

		return [
			'order_amount' => OrderGoodsAmount::in_cart(),
			'times_passed' => count( array_filter( $times ) ),
		] + ( $days ? [ 'day' => $at->format( 'Y-m-d' ) ] : [] ) + ( $steps ? [ 'parcel' => self::cart_measures() ] : [] );
	}

	/** Moves when staff change the weight or size of a product that is in the cart. */
	private static function cart_measures(): string {
		$cart  = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->cart ?? null ) : null;
		$items = is_object( $cart ) && method_exists( $cart, 'get_cart' ) ? $cart->get_cart() : [];

		return implode( ' ', array_map( static fn ( array $piece ): string => $piece[0]->key(), ParcelContents::of_cart_items( $items )->pieces() ) );
	}
}
