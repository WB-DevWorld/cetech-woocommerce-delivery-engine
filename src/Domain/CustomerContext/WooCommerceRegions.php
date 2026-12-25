<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\CustomerContext;

/**
 * The regions of a country, in two lists that are usually the same.
 *
 * `shown` is what WooCommerce's address forms offer. A plugin may have replaced it, for example with
 * a list of cities. `native` is always the real regions, so Delivery Areas, town lists and names
 * never take a city for a region.
 */
final class WooCommerceRegions {

	/** @var array<string, array<string, array<string, string>>> File and language => country => code => name. */
	private static array $own = [];

	/** @return array<string, string> Code => name, as the checkout offers them. */
	public static function shown( string $country ): array {
		$countries = self::countries();
		if ( '' === $country || null === $countries || ! method_exists( $countries, 'get_states' ) ) {
			return [];
		}
		$states = $countries->get_states( strtoupper( trim( $country ) ) );

		return is_array( $states ) ? $states : [];
	}

	/** @return array<string, string> Code => name of the real regions. */
	public static function native( string $country ): array {
		$shown = self::shown( $country );

		return [] === self::substitutes( $country, $shown ) ? $shown : self::own( $country );
	}

	/**
	 * What the checkout offers instead of the country's regions. Empty when at least one real region
	 * is still offered, because then a plugin only shortened or extended the list, and empty for a
	 * country where WooCommerce lists no regions itself, because there a plugin only fills a gap.
	 *
	 * @param array<string, string>|null $shown
	 *
	 * @return array<string, string>
	 */
	public static function substitutes( string $country, ?array $shown = null ): array {
		$shown = $shown ?? self::shown( $country );
		$own   = [] === $shown ? [] : self::own( $country );

		return [] === $own || [] !== array_intersect_key( $shown, $own ) ? [] : $shown;
	}

	/** @return array<string, string> */
	private static function own( string $country ): array {
		$wc   = function_exists( 'WC' ) ? WC() : null;
		$file = is_object( $wc ) && method_exists( $wc, 'plugin_path' ) ? $wc->plugin_path() . '/i18n/states.php' : '';
		$key  = $file . '|' . ( function_exists( 'determine_locale' ) ? (string) determine_locale() : '' );
		if ( ! isset( self::$own[ $key ] ) ) {
			$list = '' !== $file && is_readable( $file ) ? include $file : [];

			self::$own[ $key ] = is_array( $list ) ? $list : [];
		}
		$regions = self::$own[ $key ][ strtoupper( trim( $country ) ) ] ?? [];

		return is_array( $regions ) ? $regions : [];
	}

	private static function countries(): ?object {
		$wc = function_exists( 'WC' ) ? WC() : null;

		return is_object( $wc ) && isset( $wc->countries ) && is_object( $wc->countries ) ? $wc->countries : null;
	}
}
