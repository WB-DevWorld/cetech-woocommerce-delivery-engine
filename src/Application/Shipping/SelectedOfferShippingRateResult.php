<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipping;

use CetechDeliveryEngine\Domain\RateCard\PriceRules;

/**
 * Package shipping calculation outcome (server-side only).
 */
final class SelectedOfferShippingRateResult {

	public function __construct(
		public readonly bool $success,
		public readonly ?string $total_amount,
		public readonly ?string $currency,
		public readonly ?string $block_reason,
		public readonly ?string $charge_type = null,
		public readonly ?PriceRules $price_rules = null
	) {
	}

	public static function quoted( string $total_amount, string $currency, ?string $charge_type = null, ?PriceRules $price_rules = null ): self {
		return new self( true, $total_amount, $currency, null, $charge_type, $price_rules );
	}

	public static function blocked( string $block_reason, ?PriceRules $price_rules = null ): self {
		return new self( false, null, null, $block_reason, null, $price_rules );
	}
}
