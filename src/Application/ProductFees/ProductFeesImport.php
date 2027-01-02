<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ProductFees;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Domain\ProductFees\CountryFees;
use CetechDeliveryEngine\Domain\ProductFees\InvalidCountryFees;

/**
 * Takes the fees per product and country from the system that owns them, and reads them back.
 *
 * Each SKU is judged alone: a wrong one is named and keeps what it had, the others are saved. What is
 * sent replaces all countries of that product, so sending the same again changes nothing.
 */
final class ProductFeesImport {

	public const SAVED = 'saved';

	public const UNCHANGED = 'unchanged';

	public const REFUSED = 'refused';

	public const UNKNOWN_SKU = 'unknown_sku';

	public const REPEATED_SKU = 'repeated_sku';

	public const INVALID_FEES = 'invalid_fees';

	public const NOT_SAVED = 'not_saved';

	public const STATES = [ self::SAVED, self::UNCHANGED, self::REFUSED ];

	public const REASONS = [ self::UNKNOWN_SKU, self::REPEATED_SKU, self::INVALID_FEES, self::NOT_SAVED ];

	/** Whether amounts in this currency can be charged by this shop. */
	public static function takes_currency( string $currency ): bool {
		return in_array( $currency, [ ShopCurrency::of_shop(), ...ShopCurrency::convertible_to( ShopCurrency::of_shop() ) ], true );
	}

	/**
	 * @param array<mixed> $products Each with `sku` and `countries`.
	 *
	 * @return array{dry_run: bool, products: list<array{sku: string, product_id: int|null, state: string, reason: string|null, field: string|null}>}
	 */
	public function take( string $currency, array $products, bool $dry_run ): array {
		$seen    = [];
		$answers = [];
		$changed = false;

		foreach ( $products as $product ) {
			$sku    = is_array( $product ) && is_scalar( $product['sku'] ?? null ) ? trim( (string) $product['sku'] ) : '';
			$id     = self::product_of( $sku );
			$answer = [ 'sku' => $sku, 'product_id' => $id, 'state' => self::REFUSED, 'reason' => null, 'field' => null ];

			if ( null === $id ) {
				$answers[] = [ 'reason' => self::UNKNOWN_SKU ] + $answer;
				continue;
			}
			if ( isset( $seen[ $id ] ) ) {
				$answers[] = [ 'reason' => self::REPEATED_SKU ] + $answer;
				continue;
			}
			$seen[ $id ] = true;

			try {
				$fees = CountryFees::from_input( $currency, $product['countries'] ?? null )->to_array();
			} catch ( InvalidCountryFees $invalid ) {
				$answers[] = [ 'reason' => self::INVALID_FEES, 'field' => $invalid->field ] + $answer;
				continue;
			}

			$stored = ProductCountryFees::stored( $id )?->to_array();

			if ( $fees === $stored || ( null === $stored && [] === $fees['countries'] && ! metadata_exists( 'post', $id, ProductCountryFees::META_KEY ) ) ) {
				$answers[] = [ 'state' => self::UNCHANGED ] + $answer;
				continue;
			}

			if ( ! $dry_run ) {
				[] === $fees['countries'] ? delete_post_meta( $id, ProductCountryFees::META_KEY ) : update_post_meta( $id, ProductCountryFees::META_KEY, $fees );
				$now = ProductCountryFees::stored( $id )?->to_array();

				if ( $now !== ( [] === $fees['countries'] ? null : $fees ) ) {
					$answers[] = [ 'reason' => self::NOT_SAVED ] + $answer;
					continue;
				}
				$changed = true;
			}

			$answers[] = [ 'state' => self::SAVED ] + $answer;
		}

		if ( $changed && class_exists( \WC_Cache_Helper::class ) ) {
			\WC_Cache_Helper::get_transient_version( 'shipping', true ); // Open carts must not keep the price from before.
		}

		return [ 'dry_run' => $dry_run, 'products' => $answers ];
	}

	/** @return array{sku: string, product_id: int, currency: string|null, countries: array<string, array<string, string>>}|null */
	public function read( string $sku ): ?array {
		$id = self::product_of( trim( $sku ) );

		if ( null === $id ) {
			return null;
		}

		$fees = ProductCountryFees::stored( $id )?->to_array();

		return [ 'sku' => trim( $sku ), 'product_id' => $id, 'currency' => $fees['currency'] ?? null, 'countries' => $fees['countries'] ?? [] ];
	}

	private static function product_of( string $sku ): ?int {
		$id = '' === $sku ? 0 : (int) wc_get_product_id_by_sku( $sku );

		return $id > 0 ? $id : null;
	}
}
