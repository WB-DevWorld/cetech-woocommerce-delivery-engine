<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CustomerContext;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\RateQuote\OrderGoodsAmount;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * Whether an item's delivery option goes to a place, and which of its other options do.
 *
 * "Change" in the cart can send an item to a town where its option isn't offered: next day in Accra,
 * only the bus station in Kumasi. The item then had no price and nothing said why.
 */
final class DeliveryChoiceForPlace {

	public const SERVED = 'served';
	/** One other option goes there, so there is nothing to choose. */
	public const ONE_OTHER = 'one_other';
	public const SEVERAL = 'several';
	public const NONE = 'none';

	/** @param \Closure(int, int): list<ProductDeliveryOption> $options The options of a product and its variation. */
	public function __construct(
		private \Closure $options,
		private LocationAwareDeliveryOptions $served
	) {
	}

	/**
	 * @param array<string, mixed> $item
	 *
	 * @return array{state: string, chosen: string, others: list<ProductDeliveryOption>}
	 */
	public function assess( array $item, CustomerCartContext $context ): array {
		$answer = [ 'state' => self::SERVED, 'chosen' => '', 'others' => [] ];
		$place  = $context->matching_location;
		if ( ! $context->isDelivery() || ! $place instanceof MatchingLocation || ! $place->isPresent() ) {
			return $answer;
		}

		$product_id   = (int) ( $item['product_id'] ?? 0 );
		$variation_id = (int) ( $item['variation_id'] ?? 0 );
		$quote        = ProductPageQuoteContext::from_request( $product_id, $variation_id, max( 1, (int) ( $item['quantity'] ?? 1 ) ), OrderGoodsAmount::in_cart() );
		$chosen       = [];
		$others       = [];
		foreach ( ( $this->options )( $product_id, $variation_id ) as $option ) {
			if ( ! $option->is_available || FulfilmentChoice::Delivery->value !== $option->fulfilment_choice ) {
				continue;
			}
			if ( $option->delivery_offer_id === $context->delivery_offer_id ) {
				$chosen[] = $option;
			} else {
				$others[] = $option;
			}
		}
		// An option that is gone altogether is told by the check of the whole cart. The chosen one is asked
		// alone: it stays when only its hour is over for today.
		if ( [] === $chosen || [] !== $this->going_there( $chosen, $place, $quote ) ) {
			return $answer;
		}

		$others = $this->going_there( $others, $place, $quote );
		// The kind of goods stays as it was: an item in store doesn't become one from abroad unasked.
		$alike = array_values( array_filter( $others, static fn ( ProductDeliveryOption $option ): bool => $option->fulfilment_availability === $chosen[0]->fulfilment_availability ) );

		return [
			'state'  => match ( true ) {
				[] === $others => self::NONE,
				1 === count( $others ) && 1 === count( $alike ) => self::ONE_OTHER,
				default => self::SEVERAL,
			},
			'chosen' => self::label( $chosen[0] ),
			'others' => $others,
		];
	}

	public static function label( ProductDeliveryOption $option ): string {
		$label = trim( (string) $option->delivery_offer_public_label );

		return '' !== $label ? $label : __( 'Delivery', 'cetech-woocommerce-delivery-engine' );
	}

	/** @param array{state: string, chosen: string, others: list<ProductDeliveryOption>} $answer */
	public static function sentence( array $answer, MatchingLocation $place ): string {
		$town  = $place->publicLocalityLabel();
		$names = implode( ', ', array_unique( array_map( self::label( ... ), $answer['others'] ) ) );

		return match ( $answer['state'] ) {
			/* translators: 1: delivery option, 2: place, 3: another delivery option */
			self::ONE_OTHER => sprintf( __( '%1$s is not offered to %2$s. This item now has: %3$s. Please check its price and delivery day.', 'cetech-woocommerce-delivery-engine' ), $answer['chosen'], $town, $names ),
			/* translators: 1: delivery option, 2: place, 3: delivery options to choose from */
			self::SEVERAL => sprintf( __( '%1$s is not offered to %2$s. Please choose another delivery method for this item: %3$s.', 'cetech-woocommerce-delivery-engine' ), $answer['chosen'], $town, $names ),
			/* translators: %s: place */
			self::NONE => sprintf( __( 'This item cannot be delivered to %s. Nothing was changed.', 'cetech-woocommerce-delivery-engine' ), $town ),
			default => '',
		};
	}

	/**
	 * @param list<ProductDeliveryOption> $options
	 *
	 * @return list<ProductDeliveryOption>
	 */
	private function going_there( array $options, MatchingLocation $place, ProductPageQuoteContext $quote ): array {
		$there = [] === $options ? [] : $this->served->filter( $options, $place, ShopCurrency::of_cart(), $quote, false );

		return array_values( array_filter( $there, static fn ( ProductDeliveryOption $option ): bool => FulfilmentChoice::Delivery->value === $option->fulfilment_choice ) );
	}
}
