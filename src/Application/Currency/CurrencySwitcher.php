<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Currency;

/** A plugin that lets shoppers see and pay prices in another currency than the shop's own. */
interface CurrencySwitcher {

	/**
	 * Currency that product prices, cart lines and shipping rates are in, in PHP, in this request.
	 * Empty when get_woocommerce_currency() already says it.
	 */
	public function cart_currency(): string;

	/**
	 * Currency the switcher takes saved amounts to be in. It has its own setting for this, which can
	 * differ from the currency in WooCommerce's settings.
	 */
	public function base_currency(): string;

	/** @return array<string, float> Units of each currency that are worth the same, by currency code. */
	public function rates(): array;

	/** Whether the switcher multiplies the cost of a shipping method, which it takes to be in its base currency. */
	public function converts_shipping_rates(): bool;

	/**
	 * What the switcher itself makes of a shipping cost in its base currency, its own rounding included.
	 * Null when it only multiplies by the rate.
	 */
	public function converted_shipping_cost( float $cost ): ?float;

	/** Called once, for the switcher that is used: the place for hooks that keep it away from delivery prices. */
	public function connect(): void;
}
