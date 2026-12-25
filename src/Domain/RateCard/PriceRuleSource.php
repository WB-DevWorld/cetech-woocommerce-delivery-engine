<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\RateCard;

interface PriceRuleSource {

	/**
	 * Stored rules by rate card ID. False marks rules that cannot be read.
	 *
	 * @return array<int, array<string, string>|false>
	 */
	public function all(): array;

	/** Forgets what this request has read. */
	public function clear(): void;
}
