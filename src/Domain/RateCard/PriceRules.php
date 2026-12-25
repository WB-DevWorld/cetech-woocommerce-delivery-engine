<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\RateCard;

/**
 * Everyday rules on one Delivery Charge: free delivery from an order amount, an order-by time and
 * a minimum order, whether the option closes on days on which it cannot arrive the same day, and
 * higher prices from a weight or from the length of the longest side.
 *
 * The delivery fee, or the fee after the order-by time, is the price below the first step. Of that
 * fee and every step that is reached the highest is charged. Free delivery comes after that and
 * covers the steps too, unless steps_when_free is on: then a free order still pays its step.
 *
 * Amounts are in the currency of the Delivery Charge; a quote carries them in the currency of the quote. Times are shop local times. An amount counts
 * from exactly that amount; a time counts until just before that time, so with 15:00 an order at
 * 14:59:59 is in time and one at 15:00:00 is not.
 */
final class PriceRules {

	/** Key of the rules on a rate card row, and `rule_key` in the rate_card_rules table. */
	public const KEY = 'price_rules';

	private function __construct(
		public readonly ?string $free_from_amount,
		public readonly ?string $free_until_time,
		public readonly ?string $order_by_time,
		public readonly ?string $late_amount,
		public readonly ?string $minimum_amount,
		public readonly ?string $same_day_only = null,
		/** @var list<array{from: string, amount: string}>|null */
		public readonly ?array $weight_steps = null,
		public readonly ?string $weight_unit = null,
		/** @var list<array{from: string, amount: string}>|null */
		public readonly ?array $size_steps = null,
		public readonly ?string $size_unit = null,
		public readonly ?string $steps_when_free = null
	) {
	}

	public static function none(): self {
		return new self( null, null, null, null, null );
	}

	/**
	 * @param array<string, mixed> $data Blank and missing values mean "not set".
	 *
	 * @throws \InvalidArgumentException With a staff-facing message.
	 */
	public static function from_array( array $data ): self {
		$weight = self::steps( $data['weight_steps'] ?? null, __( 'Price by weight', 'cetech-woocommerce-delivery-engine' ) );
		$size   = self::steps( $data['size_steps'] ?? null, __( 'Price by size', 'cetech-woocommerce-delivery-engine' ) );
		$rules  = new self(
			self::amount( $data['free_from_amount'] ?? null, __( 'Free delivery from', 'cetech-woocommerce-delivery-engine' ), false ),
			self::time( $data['free_until_time'] ?? null, __( 'Free delivery only for orders before', 'cetech-woocommerce-delivery-engine' ) ),
			self::time( $data['order_by_time'] ?? null, __( 'Order before', 'cetech-woocommerce-delivery-engine' ) ),
			self::amount( $data['late_amount'] ?? null, __( 'Fee after that time', 'cetech-woocommerce-delivery-engine' ), true ),
			self::amount( $data['minimum_amount'] ?? null, __( 'Minimum order', 'cetech-woocommerce-delivery-engine' ), false ),
			self::tick( $data['same_day_only'] ?? null, __( 'Only when it arrives the same day', 'cetech-woocommerce-delivery-engine' ) ),
			$weight,
			null === $weight ? null : self::unit( $data['weight_unit'] ?? null, ParcelMeasure::WEIGHT_UNITS ),
			$size,
			null === $size ? null : self::unit( $data['size_unit'] ?? null, ParcelMeasure::SIZE_UNITS ),
			self::tick( $data['steps_when_free'] ?? null, __( 'Weight and size prices also for free orders', 'cetech-woocommerce-delivery-engine' ) )
		);

		if ( null !== $rules->free_until_time && null === $rules->free_from_amount ) {
			throw new \InvalidArgumentException( __( 'Set the order amount for free delivery, or clear its time.', 'cetech-woocommerce-delivery-engine' ) );
		}

		if ( null !== $rules->late_amount && null === $rules->order_by_time ) {
			throw new \InvalidArgumentException( __( 'Set the order-by time, or clear the fee after that time.', 'cetech-woocommerce-delivery-engine' ) );
		}

		if ( null !== $rules->steps_when_free && ( null === $rules->free_from_amount || ! $rules->has_steps() ) ) {
			throw new \InvalidArgumentException( __( 'Charging weight and size prices on free orders needs both an order amount for free delivery and at least one weight or size price.', 'cetech-woocommerce-delivery-engine' ) );
		}

		return $rules;
	}

	/**
	 * Reads what a rate card row carries. A row without the key has no rules.
	 *
	 * @param array<string, mixed> $row
	 *
	 * @throws \InvalidArgumentException When the stored rules cannot be read. The price is then unknown.
	 */
	public static function from_row( array $row ): self {
		$value = $row[ self::KEY ] ?? [];

		if ( '' === $value ) {
			return self::none();
		}

		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}

		if ( ! is_array( $value ) ) {
			throw new \InvalidArgumentException( __( 'The price rules of this Delivery Charge cannot be read.', 'cetech-woocommerce-delivery-engine' ) );
		}

		return self::from_array( $value );
	}

	/**
	 * The same rules in another currency.
	 *
	 * @param callable(string): string $price Converts what the customer pays.
	 * @param callable(string): string $limit Converts an amount that the order has to reach.
	 */
	public function in_currency( callable $price, callable $limit ): self {
		$convert = static fn ( ?string $value, callable $converter ): ?string => null === $value ? null : $converter( $value );
		$steps   = static fn ( ?array $rows ): ?array => null === $rows ? null : array_map( static fn ( array $row ): array => [ 'from' => $row['from'], 'amount' => $price( $row['amount'] ) ], $rows );

		return new self(
			$convert( $this->free_from_amount, $limit ),
			$this->free_until_time,
			$this->order_by_time,
			$convert( $this->late_amount, $price ),
			$convert( $this->minimum_amount, $limit ),
			$this->same_day_only,
			$steps( $this->weight_steps ),
			$this->weight_unit,
			$steps( $this->size_steps ),
			$this->size_unit,
			$this->steps_when_free
		);
	}

	public function is_empty(): bool {
		return [] === $this->to_array();
	}

	/** @return array<string, string|list<array{from: string, amount: string}>> Only the values that are set. */
	public function to_array(): array {
		return array_filter( get_object_vars( $this ), static fn ( mixed $value ): bool => null !== $value );
	}

	/** @return list<string> Times of day at which this charge can change. */
	public function times(): array {
		return array_values( array_filter( [ $this->free_until_time, $this->order_by_time ] ) );
	}

	public function has_steps(): bool {
		return null !== $this->weight_steps || null !== $this->size_steps;
	}

	/** The fee for a parcel: the given fee, or the highest step it reaches when that is more. */
	public function fee( string $fee, ParcelMeasure $parcel ): string {
		foreach ( $this->weight_steps ?? [] as $step ) {
			$fee = $parcel->weighs( $step['from'], (string) $this->weight_unit ) ? self::higher( $fee, $step['amount'] ) : $fee;
		}

		foreach ( $this->size_steps ?? [] as $step ) {
			$fee = $parcel->is_as_long_as( $step['from'], (string) $this->size_unit ) ? self::higher( $fee, $step['amount'] ) : $fee;
		}

		return $fee;
	}

	private static function higher( string $left, string $right ): string {
		return self::units( $right ) > self::units( $left ) ? $right : $left;
	}

	public function is_late( string $time ): bool {
		return null !== $this->order_by_time && $time >= $this->order_by_time;
	}

	public function is_free( ?string $order_amount, string $time ): bool {
		return null !== $this->free_from_amount && null !== $order_amount
			&& self::units( $order_amount ) >= self::units( $this->free_from_amount )
			&& ( null === $this->free_until_time || $time < $this->free_until_time );
	}

	public function is_below_minimum( ?string $order_amount ): bool {
		return null !== $this->minimum_amount && null !== $order_amount
			&& self::units( $order_amount ) < self::units( $this->minimum_amount );
	}

	/** Four decimals as a whole number, so 9999.99 and 10000.00 never meet through rounding. */
	private static function units( string $amount ): int {
		return (int) round( (float) $amount * 10000 );
	}

	private static function amount( mixed $value, string $label, bool $zero_allowed ): ?string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : ( null === $value ? '' : 'x' );

		if ( '' === $value ) {
			return null;
		}

		if ( 1 !== preg_match( '/\A[0-9]{1,12}(?:\.[0-9]{1,4})?\z/D', $value ) || ( ! $zero_allowed && 0 === self::units( $value ) ) ) {
			throw new \InvalidArgumentException(
				sprintf(
					$zero_allowed
						/* translators: %s: field name */
						? __( '“%s” must be an amount of zero or more, such as 50 or 50.00.', 'cetech-woocommerce-delivery-engine' )
						/* translators: %s: field name */
						: __( '“%s” must be an amount above zero, such as 500 or 500.00.', 'cetech-woocommerce-delivery-engine' ),
					$label
				)
			);
		}

		return number_format( (float) $value, 4, '.', '' );
	}

	/**
	 * Price steps in rising order. Rows left blank are dropped.
	 *
	 * @return list<array{from: string, amount: string}>|null
	 */
	private static function steps( mixed $value, string $label ): ?array {
		if ( null === $value || '' === $value ) {
			return null;
		}

		$steps = [];

		foreach ( is_array( $value ) ? $value : [ 'x' ] as $row ) {
			$from   = self::amount( is_array( $row ) ? $row['from'] ?? null : 'x', $label, false );
			$amount = self::amount( is_array( $row ) ? $row['amount'] ?? null : 'x', $label, true );

			if ( null === $from && null === $amount ) {
				continue;
			}

			if ( null === $from || null === $amount ) {
				/* translators: %s: field name */
				throw new \InvalidArgumentException( sprintf( __( '“%s”: fill in both boxes of a row, or leave both blank.', 'cetech-woocommerce-delivery-engine' ), $label ) );
			}

			$steps[] = [ 'from' => $from, 'amount' => $amount ];
		}

		usort( $steps, static fn ( array $left, array $right ): int => self::units( $left['from'] ) <=> self::units( $right['from'] ) );

		foreach ( $steps as $index => $step ) {
			if ( 0 === $index ) {
				continue;
			}

			if ( self::units( $step['from'] ) === self::units( $steps[ $index - 1 ]['from'] ) ) {
				/* translators: %s: field name */
				throw new \InvalidArgumentException( sprintf( __( '“%s”: two rows start at the same point.', 'cetech-woocommerce-delivery-engine' ), $label ) );
			}

			if ( self::units( $step['amount'] ) < self::units( $steps[ $index - 1 ]['amount'] ) ) {
				/* translators: %s: field name */
				throw new \InvalidArgumentException( sprintf( __( '“%s”: a heavier or longer parcel cannot cost less than a smaller one.', 'cetech-woocommerce-delivery-engine' ), $label ) );
			}
		}

		return [] === $steps ? null : $steps;
	}

	/** @param array<string, float> $units */
	private static function unit( mixed $value, array $units ): string {
		if ( ! is_string( $value ) || ! isset( $units[ $value ] ) ) {
			throw new \InvalidArgumentException( __( 'The unit of the weight or size prices is not one that WooCommerce uses.', 'cetech-woocommerce-delivery-engine' ) );
		}

		return $value;
	}

	private static function tick( mixed $value, string $label ): ?string {
		if ( in_array( $value, [ null, '', '0', 0, false ], true ) ) {
			return null;
		}

		if ( ! in_array( $value, [ '1', 1, true ], true ) ) {
			/* translators: %s: field name */
			throw new \InvalidArgumentException( sprintf( __( '“%s” is either on (1) or off (blank).', 'cetech-woocommerce-delivery-engine' ), $label ) );
		}

		return '1';
	}

	private static function time( mixed $value, string $label ): ?string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : ( null === $value ? '' : 'x' );

		if ( '' === $value ) {
			return null;
		}

		if ( 1 !== preg_match( '/\A((?:[01][0-9]|2[0-3]):[0-5][0-9])(?::00)?\z/D', $value, $match ) || '00:00' === $match[1] ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: %s: field name */
					__( '“%s” must be a time of day after midnight, such as 15:00.', 'cetech-woocommerce-delivery-engine' ),
					$label
				)
			);
		}

		return $match[1];
	}
}
