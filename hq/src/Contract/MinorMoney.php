<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Contract;

/**
 * Money at the edge of HQ: decimal text with exactly the currency's minor digits, held as an integer
 * number of minor units. No float is involved, and nothing is ever converted between currencies.
 */
final class MinorMoney {

	/** ISO 4217 currencies whose minor digits are not 2. */
	private const DIGITS = [
		'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0,
		'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
		'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
	];

	/** Whole digits accepted, so that sums stay far inside a 64-bit integer. */
	private const MAX_WHOLE_DIGITS = 12;

	private function __construct( public readonly int $minor, public readonly string $currency ) {
	}

	public static function digits( string $currency ): int {
		return self::DIGITS[ $currency ] ?? 2;
	}

	public static function zero( string $currency ): self {
		return new self( 0, self::currency( $currency ) );
	}

	/**
	 * An amount from the engine's rate cards (4 decimals), rounded half up to the minor digits.
	 *
	 * @throws \InvalidArgumentException When the text is not a plain, non-negative decimal.
	 */
	public static function rounded( string $amount, string $currency ): self {
		$currency = self::currency( $currency );
		$digits   = self::digits( $currency );
		[ $whole, $fraction ] = self::parts( $amount );
		$fraction = str_pad( $fraction, $digits + 1, '0' );
		$minor    = (int) ( $whole . substr( $fraction, 0, $digits ) );

		return new self( (int) $fraction[ $digits ] >= 5 ? $minor + 1 : $minor, $currency );
	}

	/**
	 * An amount sent by a client. More decimals than the currency has are refused, never rounded.
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function exact( string $amount, string $currency ): self {
		$currency = self::currency( $currency );
		$digits   = self::digits( $currency );
		[ $whole, $fraction ] = self::parts( $amount );
		if ( strlen( $fraction ) > $digits && '' !== trim( substr( $fraction, $digits ), '0' ) ) {
			throw new \InvalidArgumentException( sprintf( 'Amount %s has more decimals than %s allows.', $amount, $currency ) );
		}

		return new self( (int) ( $whole . substr( str_pad( $fraction, $digits, '0' ), 0, $digits ) ), $currency );
	}

	public function plus( self $other ): self {
		if ( $other->currency !== $this->currency ) {
			throw new \LogicException( 'Amounts in different currencies cannot be added.' );
		}

		return new self( $this->minor + $other->minor, $this->currency );
	}

	public function equals( self $other ): bool {
		return $this->currency === $other->currency && $this->minor === $other->minor;
	}

	public function reaches( self $other ): bool {
		return $this->currency === $other->currency && $this->minor >= $other->minor;
	}

	public function text(): string {
		$digits = self::digits( $this->currency );
		if ( 0 === $digits ) {
			return (string) $this->minor;
		}
		$padded = str_pad( (string) $this->minor, $digits + 1, '0', STR_PAD_LEFT );

		return substr( $padded, 0, -$digits ) . '.' . substr( $padded, -$digits );
	}

	/**
	 * @return array{amount: string, currency: string, tax_inclusive?: bool}
	 */
	public function to_array( ?bool $tax_inclusive = null ): array {
		$money = [ 'amount' => $this->text(), 'currency' => $this->currency ];
		if ( null !== $tax_inclusive ) {
			$money['tax_inclusive'] = $tax_inclusive;
		}

		return $money;
	}

	private static function currency( string $currency ): string {
		if ( 1 !== preg_match( '/\A[A-Z]{3}\z/', $currency ) ) {
			throw new \InvalidArgumentException( 'A currency is three capital letters.' );
		}

		return $currency;
	}

	/**
	 * @return array{string, string}
	 */
	private static function parts( string $amount ): array {
		if ( 1 !== preg_match( '/\A([0-9]{1,' . self::MAX_WHOLE_DIGITS . '})(?:\.([0-9]{1,8}))?\z/', $amount, $found ) ) {
			throw new \InvalidArgumentException( 'An amount is a non-negative decimal written as text.' );
		}

		return [ $found[1], $found[2] ?? '' ];
	}
}
