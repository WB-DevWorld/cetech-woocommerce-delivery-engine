<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Currency\ConvertedShippingRates;
use CetechDeliveryEngine\Application\Currency\CurrencySwitcher;
use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Integrations\Currency\WoocsCurrencySwitcher;

/**
 * Converts delivery prices once when a shop has a currency switcher.
 *
 * It has no switch: a wrong price is never wanted, and without a switcher nothing changes.
 */
final class CurrencyModule implements PluginModule {

	/** Lets another switcher be connected: return a CurrencySwitcher. */
	public const SWITCHER_FILTER = 'cetech_de_currency_switcher';

	public function id(): string {
		return 'currency';
	}

	public function register( ServiceContainer $container ): void {
		unset( $container );
	}

	public function boot( ServiceContainer $container ): void {
		unset( $container );
		// Switchers settle the shopper's currency while they load, or on init.
		add_action( 'init', [ $this, 'connect' ], 0, 0 );
		ConvertedShippingRates::register();
	}

	public function connect(): void {
		$switcher = apply_filters( self::SWITCHER_FILTER, WoocsCurrencySwitcher::detect() );
		ShopCurrency::use_switcher( $switcher instanceof CurrencySwitcher ? $switcher : null );
	}
}
