<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\SearchData;

/**
 * What every shopper in one country can count on when buying one piece: a delivery that costs at
 * most this much and takes this many days. $same_everywhere is false when areas differ in price.
 */
final class CountryDeliveryTerms {

	public function __construct(
		public readonly string $country,
		public readonly string $highest_amount,
		public readonly bool $same_everywhere,
		public readonly DeliveryDays $days
	) {
	}
}
