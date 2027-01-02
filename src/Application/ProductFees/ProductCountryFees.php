<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ProductFees;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\RateQuote\ParcelContents;
use CetechDeliveryEngine\Domain\ProductFees\CountryFees;

/**
 * The fees per country that are stored on products, and what a parcel costs by them.
 *
 * A variation without a row for the country takes the row of its product.
 */
final class ProductCountryFees {

	public const META_KEY = '_cetech_de_country_fees';

	/** Null when a product of the parcel has no fees for the country, or nothing converts its currency. */
	public static function of_parcel( ParcelContents $parcel, string $country, string $currency ): ?ChargeParts {
		$lines = [];

		foreach ( $parcel->quantities() as [ $id, $quantity ] ) {
			if ( $quantity < 1 ) {
				continue;
			}

			$fees    = self::for_product( $id, $country );
			$amounts = $fees?->for_country( $country );

			if ( null === $fees || null === $amounts ) {
				return null;
			}

			$amounts += [ CountryFees::FURTHER_PIECE => $amounts[ CountryFees::DELIVERY ] ];

			foreach ( $amounts as $name => $amount ) {
				$converted = ShopCurrency::convert( $amount, $fees->currency, $currency );

				if ( null === $converted ) {
					return null;
				}

				$amounts[ $name ] = $converted;
			}

			$lines[] = [ $quantity, $amounts ];
		}

		if ( [] === $lines ) {
			return null;
		}

		// The dearest piece pays its delivery in full, every other piece its amount for a further piece.
		usort(
			$lines,
			static fn ( array $a, array $b ): int => [ $b[1][ CountryFees::DELIVERY ], $a[1][ CountryFees::FURTHER_PIECE ] ] <=> [ $a[1][ CountryFees::DELIVERY ], $b[1][ CountryFees::FURTHER_PIECE ] ]
		);

		$delivery = $lines[0][1][ CountryFees::DELIVERY ] - $lines[0][1][ CountryFees::FURTHER_PIECE ];
		$duty     = 0.0;
		$customs  = 0.0;

		foreach ( $lines as [ $quantity, $amounts ] ) {
			$delivery += $quantity * $amounts[ CountryFees::FURTHER_PIECE ];
			$duty     += $quantity * $amounts[ CountryFees::IMPORT_DUTY ];
			$customs  += $quantity * $amounts[ CountryFees::CUSTOMS_FEE ];
		}

		return new ChargeParts( self::round( $delivery ), self::round( $duty ), self::round( $customs ) );
	}

	/** The fees of the product itself, or of its parent when it has no row for the country. */
	private static function for_product( int $id, string $country ): ?CountryFees {
		$own = self::stored( $id );

		if ( null !== $own?->for_country( $country ) ) {
			return $own;
		}

		$parent = $id > 0 ? (int) wp_get_post_parent_id( $id ) : 0;

		return $parent > 0 ? self::stored( $parent ) : $own;
	}

	public static function stored( int $id ): ?CountryFees {
		return $id > 0 ? CountryFees::from_stored( get_post_meta( $id, self::META_KEY, true ) ) : null;
	}

	private static function round( float $amount ): string {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;

		return number_format( round( $amount, $decimals ), 4, '.', '' );
	}
}
