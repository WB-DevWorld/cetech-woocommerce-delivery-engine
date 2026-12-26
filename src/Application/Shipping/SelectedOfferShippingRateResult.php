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
		public readonly ?PriceRules $price_rules = null,
		public readonly bool $fee_after_order = false,
		/** Today is over for this option; an order placed now arrives on a later day. */
		public readonly bool $closed_today = false
	) {
	}

	public static function quoted( string $total_amount, string $currency, ?string $charge_type = null, ?PriceRules $price_rules = null, bool $closed_today = false ): self {
		return new self( true, $total_amount, $currency, null, $charge_type, $price_rules, closed_today: $closed_today );
	}

	/** No price yet: the customer orders now and the fee is agreed afterwards. Never show the zero as "free". */
	public static function fee_after_order( string $currency ): self {
		return new self( true, '0.0000', $currency, null, fee_after_order: true );
	}

	public static function blocked( string $block_reason, ?PriceRules $price_rules = null ): self {
		return new self( false, null, null, $block_reason, null, $price_rules );
	}
}
