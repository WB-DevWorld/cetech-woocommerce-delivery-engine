<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\RateQuote;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\ProductFees\ProductCountryFees;
use CetechDeliveryEngine\Domain\Enum\RateCardChargeType;
use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Domain\ValueObject\CurrencyCode;
use CetechDeliveryEngine\Domain\ValueObject\Money;

/**
 * Server-side rate quote engine.
 *
 * Used by admin quote tests and guarded WooCommerce shipping calculation (Phase 2G2+).
 */
final class RateQuoteEngine {

	public const ERROR_NO_MATCHING_RATE_CARD = 'no_matching_rate_card';

	public const ERROR_NEGATIVE_AMOUNT = 'negative_amount';

	public const ERROR_INVALID_AMOUNT = 'invalid_amount';

	public const ERROR_UNSUPPORTED_CHARGE_TYPE = 'unsupported_charge_type';

	public const ERROR_INVALID_PRICE_RULES = 'invalid_price_rules';

	public const ERROR_ORDER_BY_PASSED = 'order_by_passed';

	public const ERROR_BELOW_MINIMUM_ORDER = 'below_minimum_order';

	public const ERROR_NOT_SAME_DAY = 'not_same_day';

	/** The charge comes from the products, and one of them has no fees for this country. */
	public const ERROR_NO_PRODUCT_FEES = 'no_product_fees';

	/** The charge comes from the products, and the question names no product or no country. */
	public const ERROR_PRODUCT_NEEDED = 'product_needed';

	private ?\Closure $arrives_same_day;

	/** @param (callable(RateQuoteRequest, \DateTimeImmutable): ?bool)|null $arrives_same_day Null, or an answer of null: not known, so the option stays open. */
	public function __construct(
		private RateCardRepositoryInterface $rate_card_repository,
		?callable $arrives_same_day = null
	) {
		$this->arrives_same_day = null === $arrives_same_day ? null : \Closure::fromCallable( $arrives_same_day );
	}

	public function quote( RateQuoteRequest $request ): RateQuoteResult {
		$currency   = $request->currency->value();
		$candidates = $this->candidates( $request, $currency );

		// No charge in the shopper's currency: one in another currency is converted, once, below.
		foreach ( [] === $candidates ? ShopCurrency::convertible_to( $currency ) : [] as $other ) {
			$candidates = $this->candidates( $request, $other );

			if ( [] !== $candidates ) {
				$currency = $other;
				break;
			}
		}

		if ( [] === $candidates ) {
			return RateQuoteResult::failure(
				self::ERROR_NO_MATCHING_RATE_CARD,
				__( 'No matching active rate card found. Delivery cannot be priced.', 'cetech-woocommerce-delivery-engine' )
			);
		}

		usort(
			$candidates,
			static function ( array $left, array $right ): int {
				$left_specificity  = (int) ( $left['specificity'] ?? 0 );
				$right_specificity = (int) ( $right['specificity'] ?? 0 );

				if ( $left_specificity !== $right_specificity ) {
					return $right_specificity <=> $left_specificity;
				}

				$left_card  = $left['card'];
				$right_card = $right['card'];
				$left_prio  = (int) ( $left_card['priority'] ?? 100 );
				$right_prio = (int) ( $right_card['priority'] ?? 100 );

				if ( $left_prio !== $right_prio ) {
					return $left_prio <=> $right_prio;
				}

				return (int) ( $left_card['id'] ?? 0 ) <=> (int) ( $right_card['id'] ?? 0 );
			}
		);

		$winner      = $candidates[0]['card'];
		$charge_type = (string) ( $winner['charge_type'] ?? '' );

		if ( ! array_key_exists( 'base_amount', $winner ) || null === $winner['base_amount'] || '' === $winner['base_amount'] ) {
			return RateQuoteResult::failure(
				self::ERROR_INVALID_AMOUNT,
				__( 'Matched rate card is missing a monetary base amount. Delivery cannot be priced.', 'cetech-woocommerce-delivery-engine' )
			);
		}

		$base_amount = (string) $winner['base_amount'];

		if ( ! is_numeric( $base_amount ) ) {
			return RateQuoteResult::failure(
				self::ERROR_INVALID_AMOUNT,
				__( 'Matched rate card has a non-numeric base amount. Delivery cannot be priced as free.', 'cetech-woocommerce-delivery-engine' )
			);
		}

		if ( (float) $base_amount < 0 ) {
			return RateQuoteResult::failure(
				self::ERROR_NEGATIVE_AMOUNT,
				__( 'Matched rate card has an invalid or negative base amount.', 'cetech-woocommerce-delivery-engine' )
			);
		}

		if ( null === RateCardChargeType::tryFrom( $charge_type ) ) {
			return RateQuoteResult::failure(
				self::ERROR_UNSUPPORTED_CHARGE_TYPE,
				__( 'Matched rate card uses an unsupported charge type.', 'cetech-woocommerce-delivery-engine' )
			);
		}

		$context = $request->price_rules ?? PriceRuleContext::for_order( null );

		try {
			$charge_rules = $context->applies ? PriceRules::from_row( $winner ) : PriceRules::none();
		} catch ( \InvalidArgumentException $exception ) {
			return RateQuoteResult::failure( self::ERROR_INVALID_PRICE_RULES, $exception->getMessage() );
		}

		$requested = $request->currency->value();
		$to_price  = static fn ( string $amount ): string => $currency === $requested ? $amount : (string) ShopCurrency::convert_price( $amount, $currency, $requested );
		$to_limit  = static fn ( string $amount ): string => $currency === $requested ? $amount : (string) ShopCurrency::convert_limit( $amount, $currency, $requested );

		// The order amount is in the currency of the request, so the rules must be too.
		$rules = $charge_rules->in_currency( $to_price, $to_limit );

		$at   = $context->at ?? PriceRuleContext::request_time();
		$time = $rules->is_empty() ? '' : $at->format( 'H:i' );
		$late = $rules->is_late( $time );

		// Closed for today: the time has passed, or it would arrive on another day than the order.
		$closed = match ( true ) {
			$late && null === $rules->late_amount => self::ERROR_ORDER_BY_PASSED,
			null !== $rules->same_day_only && ! $context->any_day && null !== $this->arrives_same_day && false === ( $this->arrives_same_day )( $request, $at ) => self::ERROR_NOT_SAME_DAY,
			default                               => null,
		};

		if ( null !== $closed && ! $context->keeps_closed ) {
			return RateQuoteResult::failure(
				$closed,
				self::ERROR_ORDER_BY_PASSED === $closed
					? __( 'The order-by time of the matched Delivery Charge has passed for today.', 'cetech-woocommerce-delivery-engine' )
					: __( 'An order placed now would not arrive today, and the matched Delivery Charge is only for the same day.', 'cetech-woocommerce-delivery-engine' ),
				$rules
			);
		}

		if ( $context->enforce_minimum && $rules->is_below_minimum( $context->order_amount ) ) {
			return RateQuoteResult::failure(
				self::ERROR_BELOW_MINIMUM_ORDER,
				__( 'The order is below the minimum order of the matched Delivery Charge.', 'cetech-woocommerce-delivery-engine' ),
				$rules
			);
		}

		if ( RateCardChargeType::ProductFees->value === $charge_type ) {
			return $this->by_product( $request, $winner, $this->build_explanation( $winner, (int) $candidates[0]['specificity'], count( $candidates ) ), $rules, $closed );
		}

		$explanation = $this->build_explanation( $winner, (int) $candidates[0]['specificity'], count( $candidates ) );

		if ( $late && null !== $rules->late_amount ) {
			$base_amount  = (string) $charge_rules->late_amount;
			$explanation .= ' ' . __( 'The fee after the order-by time applies.', 'cetech-woocommerce-delivery-engine' );
		}

		if ( $rules->is_free( $context->order_amount, $time ) ) {
			$base_amount  = '0';
			$explanation .= ' ' . __( 'Free because of the order amount.', 'cetech-woocommerce-delivery-engine' );
			$steps        = null !== $rules->steps_when_free;
		} else {
			$steps = $rules->has_steps();
		}

		$quoted_amount = $this->calculate_amount( $charge_type, $base_amount, $request->quantity );

		if ( $steps ) {
			$plain_amount  = $quoted_amount;
			$quoted_amount = $this->amount_with_steps( $charge_type, $base_amount, $charge_rules, $request->parcel() );

			if ( $quoted_amount !== $plain_amount ) {
				$explanation .= ' ' . __( 'The price for this weight or size applies.', 'cetech-woocommerce-delivery-engine' );
			}
		}

		// Everything above is in the currency of the charge; the whole fee is converted once.
		$quoted_amount = $to_price( $quoted_amount );
		$money         = new Money( $quoted_amount, $request->currency );
		$line          = new RateQuoteLine( $charge_type, $money, $request->quantity );

		return RateQuoteResult::success(
			$money,
			$line,
			(int) ( $winner['id'] ?? 0 ),
			(string) ( $winner['internal_code'] ?? '' ),
			$charge_type,
			$explanation,
			$rules,
			$closed
		);
	}

	/**
	 * The charge is the sum of what its products cost to bring to the country. Its own amount, steps and
	 * free delivery don't count. A product without fees has no price, and never travels for free.
	 *
	 * @param array<string, mixed> $card
	 */
	private function by_product( RateQuoteRequest $request, array $card, string $explanation, PriceRules $rules, ?string $closed ): RateQuoteResult {
		if ( '' === $request->country || ( null === $request->contents && null === $request->product_id && null === $request->variation_id ) ) {
			return RateQuoteResult::failure( self::ERROR_PRODUCT_NEEDED, __( 'This Delivery Charge comes from the products. Name a product and a country to see a price.', 'cetech-woocommerce-delivery-engine' ), $rules );
		}

		$parts = ProductCountryFees::of_parcel( $request->parcel(), $request->country, $request->currency->value() );

		if ( null === $parts ) {
			return RateQuoteResult::failure( self::ERROR_NO_PRODUCT_FEES, __( 'A product has no delivery fees for this country, so it cannot be sent there.', 'cetech-woocommerce-delivery-engine' ), $rules );
		}

		$money = new Money( $parts->total(), $request->currency );
		$type  = RateCardChargeType::ProductFees->value;

		return RateQuoteResult::success( $money, new RateQuoteLine( $type, $money, $request->quantity ), (int) ( $card['id'] ?? 0 ), (string) ( $card['internal_code'] ?? '' ), $type, $explanation, $rules, $closed, $parts );
	}

	/**
	 * Whether an area has a charge that counts today, in this currency or in one that can be converted
	 * to it. Says nothing about one order: its weight, value or time can still leave it without a price.
	 */
	public function has_charge( int $delivery_offer_id, int $destination_zone_id, string $currency ): bool {
		$now = gmdate( 'Y-m-d H:i:s' );

		foreach ( [ $currency, ...ShopCurrency::convertible_to( $currency ) ] as $code ) {
			foreach ( $this->rate_card_repository->listActiveForQuoteMatch( $delivery_offer_id, $destination_zone_id, $code ) as $card ) {
				if ( $this->is_effective( $card, $now ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether the "Order before" time has passed for an option in an area, with no fee for later orders.
	 * A charge that belongs to a wider area is not found by this area's id, so then every charge of the option decides.
	 */
	public function order_by_has_passed( int $delivery_offer_id, ?int $destination_zone_id, \DateTimeImmutable $at ): bool {
		if ( null !== $destination_zone_id ) {
			$result = $this->quote(
				new RateQuoteRequest( $delivery_offer_id, $destination_zone_id, 1, new CurrencyCode( ShopCurrency::of_cart( 'GHS' ) ), price_rules: PriceRuleContext::on_any_day( null, $at )->with_closed_options() )
			);

			if ( self::ERROR_NO_MATCHING_RATE_CARD !== $result->error_code ) {
				return self::ERROR_ORDER_BY_PASSED === $result->closed_today;
			}
		}

		$passed = [];

		foreach ( $this->rate_card_repository->list( [ 'status' => 'active' ] ) as $card ) {
			if ( $delivery_offer_id === (int) ( $card['delivery_offer_id'] ?? 0 ) ) {
				$rules    = PriceRules::from_row( $card );
				$passed[] = null === $rules->late_amount && $rules->is_late( $at->format( 'H:i' ) );
			}
		}

		return [] !== $passed && ! in_array( false, $passed, true );
	}

	/** @return list<array{card: array<string, mixed>, specificity: int}> Charges in this currency that fit the request. */
	private function candidates( RateQuoteRequest $request, string $currency ): array {
		$now        = gmdate( 'Y-m-d H:i:s' );
		$candidates = [];

		foreach ( $this->rate_card_repository->listActiveForQuoteMatch( $request->delivery_offer_id, $request->destination_zone_id, $currency ) as $card ) {
			if (
				! $this->is_effective( $card, $now )
				|| ! $this->optional_dimension_matches( $request->logistics_profile_id, $card['logistics_profile_id'] ?? null )
				|| ! $this->optional_dimension_matches( $request->supplier_id, $card['supplier_id'] ?? null )
				|| ! $this->optional_dimension_matches( $request->origin_id, $card['origin_id'] ?? null )
			) {
				continue;
			}

			$candidates[] = [
				'card'        => $card,
				'specificity' => $this->specificity_score( $card, $request->logistics_profile_id, $request->supplier_id, $request->origin_id ),
			];
		}

		return $candidates;
	}

	/**
	 * @param array<string, mixed> $card
	 */
	private function is_effective( array $card, string $now ): bool {
		$from = isset( $card['effective_from'] ) ? trim( (string) $card['effective_from'] ) : '';
		$to   = isset( $card['effective_to'] ) ? trim( (string) $card['effective_to'] ) : '';

		if ( '' !== $from && $now < $from ) {
			return false;
		}

		if ( '' !== $to && $now > $to ) {
			return false;
		}

		return true;
	}

	/**
	 * D1: a card scoped to a specific profile, supplier or origin matches only an item that carries
	 * that same value. An unscoped card matches any item. An item without a value never matches a
	 * scoped card.
	 */
	private function optional_dimension_matches( ?int $test_value, mixed $card_value ): bool {
		$card_int = null === $card_value || '' === $card_value ? null : (int) $card_value;

		if ( null === $card_int || $card_int <= 0 ) {
			return true;
		}

		if ( null === $test_value || $test_value <= 0 ) {
			return false;
		}

		return $test_value === $card_int;
	}

	/**
	 * @param array<string, mixed> $card
	 */
	private function specificity_score(
		array $card,
		?int $logistics_profile_id,
		?int $supplier_id,
		?int $origin_id
	): int {
		$score = 0;

		if ( null !== $logistics_profile_id && $logistics_profile_id > 0 ) {
			$card_lp = isset( $card['logistics_profile_id'] ) ? (int) $card['logistics_profile_id'] : 0;

			if ( $card_lp > 0 && $card_lp === $logistics_profile_id ) {
				++$score;
			}
		}

		if ( null !== $supplier_id && $supplier_id > 0 ) {
			$card_supplier = isset( $card['supplier_id'] ) ? (int) $card['supplier_id'] : 0;

			if ( $card_supplier > 0 && $card_supplier === $supplier_id ) {
				++$score;
			}
		}

		if ( null !== $origin_id && $origin_id > 0 ) {
			$card_origin = isset( $card['origin_id'] ) ? (int) $card['origin_id'] : 0;

			if ( $card_origin > 0 && $card_origin === $origin_id ) {
				++$score;
			}
		}

		return $score;
	}

	/** A fee per shipment looks at the whole parcel, a fee per item at each piece by itself. */
	private function amount_with_steps( string $charge_type, string $base_amount, PriceRules $rules, ParcelContents $parcel ): string {
		if ( RateCardChargeType::FixedPerItem->value !== $charge_type ) {
			return $this->calculate_amount( $charge_type, $rules->fee( $base_amount, $parcel->together() ), 1 );
		}

		$total = '0.0000';

		foreach ( $parcel->pieces() as [ $piece, $quantity ] ) {
			$amount = $this->calculate_amount( $charge_type, $rules->fee( $base_amount, $piece ), $quantity );
			$total  = function_exists( 'bcadd' ) ? bcadd( $total, $amount, 4 ) : number_format( (float) $total + (float) $amount, 4, '.', '' );
		}

		return $total;
	}

	private function calculate_amount( string $charge_type, string $base_amount, int $quantity ): string {
		if ( RateCardChargeType::FixedPerItem->value === $charge_type ) {
			if ( function_exists( 'bcmul' ) ) {
				return bcmul( $base_amount, (string) $quantity, 4 );
			}

			return number_format( (float) $base_amount * $quantity, 4, '.', '' );
		}

		return number_format( (float) $base_amount, 4, '.', '' );
	}

	/**
	 * @param array<string, mixed> $card
	 */
	private function build_explanation( array $card, int $specificity, int $candidate_count ): string {
		$parts = [
			sprintf(
				/* translators: 1: rate card code, 2: numeric priority */
				__( 'Matched rate card "%1$s" with priority %2$d.', 'cetech-woocommerce-delivery-engine' ),
				(string) ( $card['internal_code'] ?? '' ),
				(int) ( $card['priority'] ?? 100 )
			),
		];

		if ( $specificity > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of exact optional dimension matches */
				_n(
					'%d exact optional dimension match.',
					'%d exact optional dimension matches.',
					$specificity,
					'cetech-woocommerce-delivery-engine'
				),
				$specificity
			);
		} else {
			$parts[] = __( 'Selected from wildcard optional dimensions.', 'cetech-woocommerce-delivery-engine' );
		}

		if ( $candidate_count > 1 ) {
			$parts[] = sprintf(
				/* translators: %d: number of candidate rate cards */
				_n(
					'%d candidate rate card was considered.',
					'%d candidate rate cards were considered.',
					$candidate_count,
					'cetech-woocommerce-delivery-engine'
				),
				$candidate_count
			);
		}

		return implode( ' ', $parts );
	}
}
