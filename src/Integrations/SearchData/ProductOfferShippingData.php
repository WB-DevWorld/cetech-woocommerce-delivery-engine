<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\SearchData;

use CetechDeliveryEngine\Application\SearchData\CountryDeliveryTerms;
use CetechDeliveryEngine\Application\SearchData\DeliveryDays;
use CetechDeliveryEngine\Application\SearchData\ProductDeliveryTerms;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;
use WC_Product;

/**
 * Adds delivery price and days (schema.org OfferShippingDetails) to the product data that
 * WooCommerce prints on a product page for search engines.
 *
 * Covers what WooCommerce itself gives one offer for: a simple product, or one variation named in
 * the address of the page. WooCommerce 11.4 and later already name the countries of the shop's
 * shipping zones, without price or days. Better terms replace that; a product that can only be
 * collected loses it; in every other case it stays as it was.
 *
 * Nothing here depends on the visitor, so a page cache may store the page.
 */
final class ProductOfferShippingData {

	private const CACHE_PREFIX = 'cetech_de_search_terms_';

	private const CACHE_SECONDS = 3600;

	/** @param \Closure(): ProductDeliveryTerms $terms Built only for a page that needs a new answer. */
	public function __construct(
		private \Closure $terms,
		private DeliverySettingsState $settings_state
	) {
	}

	public function register(): void {
		add_filter( 'woocommerce_structured_data_product_offer', [ $this, 'add_delivery' ], 20, 2 );
	}

	/**
	 * @param mixed $offer   The offer as WooCommerce or another plugin made it.
	 * @param mixed $product The product of the page.
	 */
	public function add_delivery( $offer, $product ): mixed {
		if ( ! is_array( $offer ) || 'Offer' !== ( $offer['@type'] ?? '' ) || ! $product instanceof WC_Product ) {
			return $offer;
		}

		try {
			$sold    = $this->sold_item( $offer, $product );
			$details = null === $sold ? null : $this->details( $sold, (string) ( $offer['priceCurrency'] ?? '' ) );
		} catch ( \Throwable ) {
			// Extra data for search engines must never break a product page.
			return $offer;
		}

		if ( null === $details ) {
			return $offer;
		}

		unset( $offer['shippingDetails'] );

		return [] === $details ? $offer : $offer + [ 'shippingDetails' => $details ];
	}

	/** @param array<string, mixed> $offer */
	private function sold_item( array $offer, WC_Product $product ): ?WC_Product {
		if ( $product->is_type( 'simple' ) ) {
			return $product->needs_shipping() ? $product : null;
		}

		if ( ! $product->is_type( 'variable' ) ) {
			return null;
		}

		// WooCommerce gives a single offer the variation's own address only when the page names exactly one.
		parse_str( (string) wp_parse_url( (string) ( $offer['url'] ?? '' ), PHP_URL_QUERY ), $query );
		$chosen = array_filter( $query, static fn ( mixed $value, int|string $key ): bool => is_string( $value ) && str_starts_with( (string) $key, 'attribute_' ), ARRAY_FILTER_USE_BOTH );

		if ( [] === $chosen ) {
			return null;
		}

		$variation = wc_get_product( \WC_Data_Store::load( 'product' )->find_matching_product_variation( $product, $chosen ) );

		return $variation instanceof WC_Product && $variation->is_type( 'variation' ) && $variation->needs_shipping() && $variation->get_permalink() === $offer['url'] ? $variation : null;
	}

	/** @return list<array<string, mixed>>|null Null: leave the offer alone. Empty: this product is not delivered. */
	private function details( WC_Product $item, string $currency ): ?array {
		$price = $item->get_price();

		if ( ! is_numeric( $price ) || '' === $currency || get_woocommerce_currency() !== $currency ) {
			return null;
		}

		$with_tax   = 'incl' === get_option( 'woocommerce_tax_display_cart' );
		$item_price = number_format( (float) ( $with_tax ? wc_get_price_including_tax( $item ) : wc_get_price_excluding_tax( $item ) ), wc_get_price_decimals(), '.', '' );
		$countries  = array_map( 'strval', array_keys( WC()->countries->get_shipping_countries() ) );
		$home       = (string) WC()->countries->get_base_country();
		$variation  = $item->is_type( 'variation' ) ? $item->get_id() : 0;
		$product    = $variation > 0 ? $item->get_parent_id() : $item->get_id();
		$settings   = $this->settings_state->read( $product, $variation );
		$state      = null === $settings ? null : hash( 'sha256', (string) wp_json_encode( [ $settings, CETECH_DE_VERSION, determine_locale(), $item_price, $currency, $countries, $home, wc_tax_enabled(), \WC_Cache_Helper::get_transient_version( 'shipping' ), (string) $item->get_date_modified(), $item->is_virtual() ] ) );
		$key        = self::CACHE_PREFIX . $item->get_id();
		$kept       = null === $state ? null : get_transient( $key );

		if ( is_array( $kept ) && ( $kept['state'] ?? '' ) === $state && array_key_exists( 'details', $kept ) ) {
			return $kept['details'];
		}

		$details = $this->fresh_details( $item, $item_price, $currency, $countries, $home );

		if ( null !== $state ) {
			set_transient( $key, [ 'state' => $state, 'details' => $details ], self::CACHE_SECONDS );
		}

		return $details;
	}

	/**
	 * @param list<string> $countries
	 *
	 * @return list<array<string, mixed>>|null
	 */
	private function fresh_details( WC_Product $item, string $item_price, string $currency, array $countries, string $home ): ?array {
		$terms = ( $this->terms )();

		if ( ! $terms->apply() || ! $this->charged_without_tax() ) {
			return null;
		}

		$variation_id = $item->is_type( 'variation' ) ? $item->get_id() : 0;
		$found        = $terms->for_product( $variation_id > 0 ? $item->get_parent_id() : $item->get_id(), $variation_id, $item_price, $currency, $countries, $home, wp_timezone() );

		return [] === $found ? null : array_map( static fn ( CountryDeliveryTerms $country ): array => self::markup( $country, $currency ), $found ?? [] );
	}

	/**
	 * Do the shop's shipping zones use the plugin's prices, with nothing added? Tax on delivery
	 * depends on the address, and the plugin's prices are without it.
	 */
	private function charged_without_tax(): bool {
		$zones   = array_map( static fn ( array $zone ): \WC_Shipping_Zone => new \WC_Shipping_Zone( (int) $zone['zone_id'] ), array_values( \WC_Shipping_Zones::get_zones() ) );
		$zones[] = new \WC_Shipping_Zone( 0 );
		$used    = false;

		foreach ( $zones as $zone ) {
			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				if ( SelectedOfferShippingMethod::METHOD_ID !== $method->id ) {
					continue;
				}

				// Not is_taxable(): that also asks whether this visitor is exempt.
				if ( wc_tax_enabled() && 'none' !== $method->tax_status ) {
					return false;
				}

				$used = true;
			}
		}

		return $used;
	}

	/** @return array<string, mixed> */
	public static function markup( CountryDeliveryTerms $terms, string $currency ): array {
		return [
			'@type'               => 'OfferShippingDetails',
			'shippingRate'        => [
				'@type'    => 'MonetaryAmount',
				( $terms->same_everywhere ? 'value' : 'maxValue' ) => wc_format_decimal( $terms->highest_amount, wc_get_price_decimals() ),
				'currency' => $currency,
			],
			'shippingDestination' => [
				'@type'          => 'DefinedRegion',
				'addressCountry' => $terms->country,
			],
			'deliveryTime'        => self::delivery_time( $terms->days ),
		];
	}

	/** @return array<string, mixed> */
	private static function delivery_time( DeliveryDays $days ): array {
		$range = static fn ( int $min, int $max ): array => [
			'@type'    => 'QuantitativeValue',
			'minValue' => $min,
			'maxValue' => $max,
			'unitCode' => 'DAY',
		];

		return [
			'@type'        => 'ShippingDeliveryTime',
			'handlingTime' => $range( $days->ready_min, $days->ready_max ),
			'transitTime'  => $range( $days->travel_min, $days->travel_max ),
		];
	}
}
