<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\ProductFees;

/**
 * What it costs to bring one piece of a product to each country: delivery, import duty and customs fee.
 *
 * A country that is missing is not served. It is never free: a zero has to be given as a zero.
 * Import duty and customs fee count for each piece. Delivery does too, unless `further_piece` gives a
 * lower amount for the pieces after the dearest one of the parcel.
 */
final class CountryFees {

	public const DELIVERY = 'delivery';

	public const FURTHER_PIECE = 'further_piece';

	public const IMPORT_DUTY = 'import_duty';

	public const CUSTOMS_FEE = 'customs_fee';

	private const NEEDED = [ self::DELIVERY, self::IMPORT_DUTY, self::CUSTOMS_FEE ];

	private const LARGEST = 99999999;

	/** @param array<string, array<string, string>> $countries Country code => amounts. */
	private function __construct( public readonly string $currency, private readonly array $countries ) {
	}

	/**
	 * @param mixed $countries Country code => the amounts as texts or numbers.
	 *
	 * @throws InvalidCountryFees With the first thing that is wrong.
	 */
	public static function from_input( mixed $currency, mixed $countries ): self {
		if ( ! is_string( $currency ) || 1 !== preg_match( '/\A[A-Z]{3}\z/', $currency ) ) {
			throw new InvalidCountryFees( 'currency' );
		}
		if ( ! is_array( $countries ) ) {
			throw new InvalidCountryFees( 'countries' );
		}

		$read = [];

		foreach ( $countries as $country => $amounts ) {
			$country = (string) $country;

			if ( 1 !== preg_match( '/\A[A-Z]{2}\z/', $country ) ) {
				throw new InvalidCountryFees( 'countries' );
			}
			if ( ! is_array( $amounts ) ) {
				throw new InvalidCountryFees( $country );
			}
			if ( [] !== ( $unknown = array_diff( array_keys( $amounts ), [ ...self::NEEDED, self::FURTHER_PIECE ] ) ) ) {
				throw new InvalidCountryFees( $country . '.' . (string) reset( $unknown ) );
			}

			foreach ( self::NEEDED as $name ) {
				$read[ $country ][ $name ] = self::amount( $amounts[ $name ] ?? null ) ?? throw new InvalidCountryFees( $country . '.' . $name );
			}

			if ( null !== ( $amounts[ self::FURTHER_PIECE ] ?? null ) ) {
				$further = self::amount( $amounts[ self::FURTHER_PIECE ] );

				if ( null === $further || (float) $further > (float) $read[ $country ][ self::DELIVERY ] ) {
					throw new InvalidCountryFees( $country . '.' . self::FURTHER_PIECE );
				}

				$read[ $country ][ self::FURTHER_PIECE ] = $further;
			}
		}

		ksort( $read );

		return new self( $currency, $read );
	}

	/** Null when nothing usable is stored. Then the product goes to no country by this table. */
	public static function from_stored( mixed $stored ): ?self {
		try {
			return is_array( $stored ) ? self::from_input( $stored['currency'] ?? null, $stored['countries'] ?? null ) : null;
		} catch ( InvalidCountryFees ) {
			return null;
		}
	}

	/** @return array{currency: string, countries: array<string, array<string, string>>} */
	public function to_array(): array {
		return [ 'currency' => $this->currency, 'countries' => $this->countries ];
	}

	/** @return array<string, string>|null Null: not sold to this country. */
	public function for_country( string $country ): ?array {
		return $this->countries[ strtoupper( $country ) ] ?? null;
	}

	private static function amount( mixed $value ): ?string {
		$text = is_int( $value ) || is_float( $value ) ? rtrim( rtrim( number_format( (float) $value, 4, '.', '' ), '0' ), '.' ) : $value;

		// At most two decimals, no spaces, signs or thousands marks: "1,250" must not become 1.
		return is_string( $text ) && 1 === preg_match( '/\A\d{1,8}(\.\d{1,2})?\z/', $text ) && (float) $text <= self::LARGEST
			? number_format( (float) $text, 2, '.', '' )
			: null;
	}
}
