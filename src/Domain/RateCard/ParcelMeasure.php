<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\RateCard;

/**
 * What a delivery weighs together, and the longest side of its longest product.
 *
 * Kept in grams and millimetres, so a price step in any unit can be compared with a product in any
 * other. Zero means that nothing is known, and then no price step is reached.
 */
final class ParcelMeasure {

	/** Grams in one of WooCommerce's weight units. */
	public const WEIGHT_UNITS = [ 'kg' => 1000.0, 'g' => 1.0, 'lbs' => 453.59237, 'oz' => 28.349523125 ];

	/** Millimetres in one of WooCommerce's size units. */
	public const SIZE_UNITS = [ 'cm' => 10.0, 'mm' => 1.0, 'm' => 1000.0, 'in' => 25.4, 'yd' => 914.4 ];

	private function __construct(
		private readonly float $grams,
		private readonly float $millimetres
	) {
	}

	public static function nothing(): self {
		return new self( 0.0, 0.0 );
	}

	/** An unknown unit measures nothing. */
	public static function of( float $weight, string $weight_unit, float $longest_side, string $size_unit ): self {
		return new self( max( 0.0, $weight ) * ( self::WEIGHT_UNITS[ $weight_unit ] ?? 0.0 ), max( 0.0, $longest_side ) * ( self::SIZE_UNITS[ $size_unit ] ?? 0.0 ) );
	}

	/** This parcel with so many pieces of another product: weights add up, the longest side does not. */
	public function with( self $product, int $quantity ): self {
		return new self( $this->grams + $product->grams * max( 0, $quantity ), max( $this->millimetres, $product->millimetres ) );
	}

	/** True from exactly this weight. */
	public function weighs( string $weight, string $unit ): bool {
		return self::reaches( $this->grams, (float) $weight * ( self::WEIGHT_UNITS[ $unit ] ?? INF ) );
	}

	/** True from exactly this length. */
	public function is_as_long_as( string $size, string $unit ): bool {
		return self::reaches( $this->millimetres, (float) $size * ( self::SIZE_UNITS[ $unit ] ?? INF ) );
	}

	/** Short text that changes when the measure does. */
	public function key(): string {
		return round( $this->grams, 3 ) . '/' . round( $this->millimetres, 3 );
	}

	/** Compared to a thousandth, so ten times 0.1 kg is one kilogram. */
	private static function reaches( float $measured, float $limit ): bool {
		return $measured > 0 && round( $measured, 3 ) >= round( $limit, 3 );
	}
}
