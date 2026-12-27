<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\Currency;

use CetechDeliveryEngine\Application\CustomerContext\MatchingLocationOptionsEndpoint;
use CetechDeliveryEngine\Application\Selector\VariationDeliveryOptionsEndpoint;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;

/**
 * The multicurrency part of WPML Multilingual & Multicurrency for WooCommerce (WCML).
 *
 * It converts every shipping cost, applies its rounding rules, and applies them once more each time
 * WooCommerce hands out the packages. The second time also happens to rates kept from an earlier page.
 */
final class WcmlCurrencySwitcher extends StoreCurrencySwitcher {

	/** @var array<string, array{cost: mixed, taxes: mixed}> By package and rate, before the second rounding. */
	private array $before_rounding = [];

	public static function detect(): ?self {
		return function_exists( 'wcml_is_multi_currency_on' ) && wcml_is_multi_currency_on() ? new self() : null;
	}

	public function rates(): array {
		$currencies = $this->currencies();

		return $this->with_base( null === $currencies ? [] : (array) $currencies->get_exchange_rates() );
	}

	public function converts_shipping_rates(): bool {
		return true;
	}

	public function converted_shipping_cost( float $cost ): ?float {
		$prices = $this->currencies()->prices ?? null;

		return is_object( $prices ) && method_exists( $prices, 'raw_price_filter' ) ? (float) $prices->raw_price_filter( $cost ) : null;
	}

	public function connect(): void {
		// In admin-ajax.php it works in the shop's own currency, except for the actions on this list.
		// Without ours, the product page would show the delivery fee in another currency than the price.
		add_filter( 'wcml_multi_currency_ajax_actions', [ $this, 'convert_our_answers_too' ] );
		// Around its own steps, which are at 10 and 11.
		add_filter( 'woocommerce_package_rates', [ $this, 'forget_converted_costs' ], 9 );
		add_filter( 'woocommerce_shipping_packages', [ $this, 'remember_costs' ], 9 );
		add_filter( 'woocommerce_shipping_packages', [ $this, 'put_costs_back' ], 12 );
	}

	/** @return array<array-key, mixed> */
	public function convert_our_answers_too( mixed $actions ): array {
		return [ ...( is_array( $actions ) ? $actions : [] ), MatchingLocationOptionsEndpoint::ACTION, VariationDeliveryOptionsEndpoint::ACTION, EmbedNames::OPTIONS_ACTION ];
	}

	/** It keeps a converted cost by rate id for the whole request, also when the delivery price has changed since. */
	public function forget_converted_costs( mixed $rates ): mixed {
		foreach ( $this->our_rates( $rates ) as $id => $rate ) {
			wp_cache_delete( $id, 'converted_shipping_cost' );
		}

		return $rates;
	}

	public function remember_costs( mixed $packages ): mixed {
		$this->before_rounding = [];

		foreach ( is_array( $packages ) ? $packages : [] as $key => $package ) {
			foreach ( $this->our_rates( $package['rates'] ?? [] ) as $id => $rate ) {
				$this->before_rounding[ $key . '|' . $id ] = [ 'cost' => $rate->get_cost(), 'taxes' => $rate->get_taxes() ];
			}
		}

		return $packages;
	}

	public function put_costs_back( mixed $packages ): mixed {
		foreach ( is_array( $packages ) ? $packages : [] as $key => $package ) {
			foreach ( $this->our_rates( $package['rates'] ?? [] ) as $id => $rate ) {
				$before = $this->before_rounding[ $key . '|' . $id ] ?? null;

				if ( null !== $before ) {
					$rate->set_cost( $before['cost'] );
					$rate->set_taxes( $before['taxes'] );
				}
			}
		}

		return $packages;
	}

	/** @return array<array-key, \WC_Shipping_Rate> */
	private function our_rates( mixed $rates ): array {
		return array_filter(
			is_array( $rates ) ? $rates : [],
			static fn ( mixed $rate ): bool => $rate instanceof \WC_Shipping_Rate && SelectedOfferShippingMethod::METHOD_ID === $rate->get_method_id()
		);
	}

	private function currencies(): ?object {
		$currencies = $GLOBALS['woocommerce_wpml']->multi_currency ?? null;

		return is_object( $currencies ) && method_exists( $currencies, 'get_exchange_rates' ) ? $currencies : null;
	}
}
