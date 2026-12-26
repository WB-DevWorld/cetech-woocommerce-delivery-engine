<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Currency\CurrencySwitcher;
use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Integrations\Currency\AeliaCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\CurcyCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\PriceBasedOnCountrySwitcher;
use CetechDeliveryEngine\Integrations\Currency\WcmlCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\WooPaymentsCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\WoocsCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\WpWhamCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\WpcCurrencySwitcher;
use CetechDeliveryEngine\Integrations\Currency\YayCurrencySwitcher;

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
	}

	public function connect(): void {
		$switcher = apply_filters( self::SWITCHER_FILTER, self::detect() );
		ShopCurrency::use_switcher( $switcher instanceof CurrencySwitcher ? $switcher : null );
	}

	/** The first one found. A shop with two at work would convert its product prices twice as well. */
	private static function detect(): ?CurrencySwitcher {
		return WoocsCurrencySwitcher::detect()
			?? WcmlCurrencySwitcher::detect()
			?? CurcyCurrencySwitcher::detect()
			?? AeliaCurrencySwitcher::detect()
			?? YayCurrencySwitcher::detect()
			?? WpWhamCurrencySwitcher::detect()
			?? WpcCurrencySwitcher::detect()
			?? PriceBasedOnCountrySwitcher::detect()
			?? WooPaymentsCurrencySwitcher::detect();
	}
}
