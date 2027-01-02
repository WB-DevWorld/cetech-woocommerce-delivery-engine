<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\RateQuote;

use CetechDeliveryEngine\Domain\RateCard\ParcelMeasure;

/**
 * The products that travel together in one delivery, for prices by weight or size.
 *
 * Weights and sizes are read from the products in WooCommerce only when a price needs them. A
 * variation without its own takes those of its product, as WooCommerce does.
 */
final class ParcelContents {

	/** @param list<array{int, int}> $lines Product or variation ID, and how many pieces. */
	private function __construct( private readonly array $lines ) {
	}

	/** @param array<int|string, mixed> $cart_items */
	public static function of_cart_items( array $cart_items ): self {
		$lines = [];

		foreach ( $cart_items as $item ) {
			if ( is_array( $item ) ) {
				$lines[] = self::line( (int) ( $item['product_id'] ?? 0 ), (int) ( $item['variation_id'] ?? 0 ), (int) ( $item['quantity'] ?? 0 ) );
			}
		}

		return new self( $lines );
	}

	public static function of_product( ?int $product_id, ?int $variation_id, int $quantity ): self {
		return new self( [ self::line( (int) $product_id, (int) $variation_id, $quantity ) ] );
	}

	public function and_product( ?int $product_id, ?int $variation_id, int $quantity ): self {
		return new self( [ ...$this->lines, self::line( (int) $product_id, (int) $variation_id, $quantity ) ] );
	}

	/** @return list<array{int, int}> Product or variation ID, and how many pieces. */
	public function quantities(): array {
		return $this->lines;
	}

	/** All pieces weighed together. */
	public function together(): ParcelMeasure {
		$parcel = ParcelMeasure::nothing();

		foreach ( $this->lines as [ $id, $quantity ] ) {
			$parcel = $parcel->with( self::measure( $id ), $quantity );
		}

		return $parcel;
	}

	/** @return list<array{ParcelMeasure, int}> One piece of each product, and how many pieces there are. */
	public function pieces(): array {
		return array_map( static fn ( array $line ): array => [ self::measure( $line[0] ), $line[1] ], $this->lines );
	}

	/** @return array{int, int} */
	private static function line( int $product_id, int $variation_id, int $quantity ): array {
		return [ $variation_id > 0 ? $variation_id : $product_id, max( 0, $quantity ) ];
	}

	private static function measure( int $id ): ParcelMeasure {
		$product = $id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;

		if ( ! $product instanceof \WC_Product ) {
			return ParcelMeasure::nothing();
		}

		return ParcelMeasure::of(
			(float) $product->get_weight(),
			self::weight_unit(),
			max( (float) $product->get_length(), (float) $product->get_width(), (float) $product->get_height() ),
			self::size_unit()
		);
	}

	/** The unit in which this shop enters weights. */
	public static function weight_unit(): string {
		return self::unit( 'woocommerce_weight_unit', ParcelMeasure::WEIGHT_UNITS );
	}

	/** The unit in which this shop enters sizes. */
	public static function size_unit(): string {
		return self::unit( 'woocommerce_dimension_unit', ParcelMeasure::SIZE_UNITS );
	}

	/** @param array<string, float> $units */
	private static function unit( string $option, array $units ): string {
		$unit = (string) get_option( $option, '' );

		return isset( $units[ $unit ] ) ? $unit : (string) array_key_first( $units );
	}
}
